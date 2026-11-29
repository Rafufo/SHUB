import base64
import csv
import hashlib
import io
import json
import uuid
import zipfile
from pathlib import PurePath
from decimal import Decimal
from subprocess import TimeoutExpired

from django import forms
from django.core.exceptions import ValidationError
from django.db import transaction
from django.db.models import Prefetch
from django.http import FileResponse, Http404, HttpResponse, HttpResponseForbidden
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import membership_for, session_required
from .agenda import csv_cell
from .annual_projection import fingerprint
from .closing_adjustments import check_owner
from .finance import binding, execute
from .fiscal import clean
from .funding_models import FundingAgreement, FundingEvidence, FundingOutcome, FundingPackage
from .funding_rules import ceilings
from .member_operations import DATE, actor_audit, documents
from .models import CulturalProject, Organization, ProjectAllocation
from .project_finance import award_usage, project_state, source_map
from .projects import read_catalog
from .sdi import bytes_from_archive

KINDS = [('invoice','Fatture passive'),('staff','Personale e collaboratori'),('volunteer','Rimborsi volontari')]
ROWS = ['id','budget','label','kind','source_key','amount','entry','basis','paid']
MAX_PACKAGE = 60*1024*1024


def money(label, minimum=Decimal('0.01')):
    return forms.DecimalField(label=label,max_digits=10,decimal_places=2,min_value=minimum)


class ProofForm(forms.Form):
    reading_profile = 'archive'
    evidence = forms.ModelChoiceField(queryset=None,label='Documento esterno in archivio')
    confirmed = forms.BooleanField(label='Confermo il documento e i dati relativi all’operazione.')

    def __init__(self,*args,org,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['evidence'].queryset=documents(org)
        self.fields['evidence'].widget.attrs['data-document-profile']=self.reading_profile
        self.fields['evidence'].label_from_instance=lambda row:f'{row.document.title} · {row.original_name}'


class ConventionForm(ProofForm):
    reading_profile = 'convention'
    reference=forms.CharField(max_length=160,label='Estremi della convenzione o dell’atto modificativo')
    starts=forms.DateField(widget=DATE,label='Inizio ammissibilità')
    ends=forms.DateField(widget=DATE,label='Fine ammissibilità')
    deadline=forms.DateField(widget=DATE,label='Termine per il rendiconto a saldo')
    rate=forms.DecimalField(label='Copertura massima dei costi ammissibili (%)',min_value=Decimal('.01'),max_value=100,max_digits=5,decimal_places=2)
    portal=forms.URLField(label='Portale del finanziatore (facoltativo)',assume_scheme='https',required=False,max_length=500)
    clauses=forms.CharField(label='Clausole e istruzioni del finanziatore',max_length=2500,widget=forms.Textarea(attrs={'rows':3}))

    def __init__(self,*args,project,current,**kwargs):
        super().__init__(*args,**kwargs)
        self.project=project
        self.budgets=list(project.budget_lines.order_by('pk'))
        self.rule_fields=[]
        if current and not self.is_bound:
            self.initial.update({field:getattr(current,field) for field in ('reference','starts','ends','deadline','rate','portal','clauses')})
            self.initial['evidence']=current.act_id
        for b in self.budgets:
            prefix=f'rule_{b.pk}_'; rule=current.rules.get(str(b.pk),{}) if current else {}
            self.fields[prefix+'limit']=forms.DecimalField(label='Massimale imputabile (€)',max_digits=10,decimal_places=2,
                min_value=Decimal('.01'),required=False,initial=rule.get('limit'))
            self.fields[prefix+'kinds']=forms.MultipleChoiceField(choices=KINDS,label='Tipi di costo',required=False,initial=rule.get('kinds',[]))
            self.fields[prefix+'paid']=forms.BooleanField(label='Saldo della fonte richiesto',required=False,initial=rule.get('paid',True))
            self.fields[prefix+'proof']=forms.BooleanField(label='Richiedi un giustificativo esterno per ogni quota',required=False,initial=rule.get('proof',False))
            self.rule_fields.append((b,[self[prefix+key] for key in ('limit','kinds','paid','proof')]))
        self.general=[self[key] for key in ('reference','evidence','starts','ends','deadline','rate','portal','clauses','confirmed')]

    def clean(self):
        data=super().clean()
        if self.errors:
            return data
        if not self.project.starts<=data['starts']<=data['ends']<=self.project.ends or data['deadline']<data['ends']:
            raise forms.ValidationError('Periodo fuori progetto o termine precedente alla fine dell’ammissibilità.')
        if data['portal'] and not data['portal'].startswith('https://'):
            raise forms.ValidationError('Indica un indirizzo HTTPS del finanziatore.')
        rules={}
        for b in self.budgets:
            prefix=f'rule_{b.pk}_'; values={key:data[prefix+key] for key in ('limit','kinds','paid','proof')}
            if not values['limit'] and not values['kinds']:
                continue
            if not values['limit'] or not values['kinds'] or values['limit']>b.amount:
                raise forms.ValidationError(f'{b.title}: indica tipi di costo e un massimale entro il budget.')
            rules[str(b.pk)]={**values,'limit':str(values['limit']),'label':b.title}
        if not rules:
            raise forms.ValidationError('Configura almeno una voce ammissibile.')
        data['rules']=rules
        return data


class ChangeForm(ProofForm):
    reading_profile = 'award_change'
    date=forms.DateField(widget=DATE,label='Data dell’atto')
    amount=money('Nuovo importo concesso (€), zero per revoca',Decimal(0))
    reference=forms.CharField(label='Estremi dell’atto',max_length=160)
    due=forms.DateField(label='Scadenza della nuova tranche in caso di aumento',widget=DATE,required=False)


class ReturnForm(ProofForm):
    reading_profile = 'award_return'
    date=forms.DateField(widget=DATE,label='Data effettiva del pagamento')
    amount=money('Importo già restituito (€)')
    reference=forms.CharField(label='Riferimento del pagamento',max_length=100)
    treasury=forms.TypedChoiceField(label='Conto di tesoreria utilizzato',coerce=int)

    def __init__(self,*args,accounts,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['treasury'].choices=[(a['codice'],a['descri']) for a in accounts]


class ReverseForm(ProofForm):
    date=forms.DateField(widget=DATE,label='Data dello storno')
    reason=forms.CharField(max_length=160,label='Motivo della rettifica')
    payment=forms.TypedChoiceField(label='Restituzione da stornare',coerce=int)

    def __init__(self,*args,returns,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['payment'].choices=[
            (row['id'], f"{row['reference_text']} · {row['amount']} €")
            for row in returns if not row['reversal']
        ]


class AttachForm(ProofForm):
    allocation=forms.ModelChoiceField(queryset=None,label='Quota da documentare')

    def __init__(self,*args,source,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['allocation'].queryset=ProjectAllocation.objects.filter(
            budget__project=source.project,award=source.external_id,withdrawn_at__isnull=True
        ).select_related('budget')
        self.fields['allocation'].label_from_instance=lambda row: (
            f"{row.source_snapshot.get('label',row.source_key)} · {row.budget.title} · {row.amount} €"
        )


class PackageForm(forms.Form):
    stage=forms.ChoiceField(choices=FundingPackage._meta.get_field('stage').choices,label='Fascicolo')
    through=forms.DateField(widget=DATE,label='Costi fino al')
    confirmed=forms.BooleanField(label='Confermo la verifica delle quote e delle coperture esterne.')


class OutcomeForm(ProofForm):
    reading_profile = 'award_receipt'
    status=forms.ChoiceField(choices=FundingOutcome._meta.get_field('status').choices,label='Esito')
    date=forms.DateField(widget=DATE,label='Data effettiva')
    reference=forms.CharField(max_length=160,label='Protocollo o riferimento del finanziatore')
    note=forms.CharField(max_length=500,label='Motivo o integrazione richiesta',required=False)


def verify_document(document):
    return bytes_from_archive(document,document.size)


def last_status(package):
    return max(package.outcomes.all(),key=lambda row:row.pk,default=None)


def prior_claims(source, exclude=None):
    packets = FundingPackage.objects.filter(agreement__source=source).exclude(pk=exclude).prefetch_related('outcomes').order_by('pk')
    occupied, accepted, pending = set(), [], False
    closing=False
    for packet in packets:
        event=last_status(packet)
        if event and event.status in ('sent','accepted'):
            occupied.update(row['id'] for row in packet.payload['costs'])
            if event.status=='accepted':
                accepted.append({'id':packet.pk,'through':str(packet.through),'protocol':event.reference,
                                 'amount':packet.payload['requested'],'sha256':packet.digest})
            else:
                pending=True
            closing |= packet.stage=='saldo'
    return occupied, accepted, pending, closing


def live_package(member,agreement,grant,catalog,stage,through,previous=None):
    project=agreement.source.project; award=agreement.source.external_id
    if not agreement.starts<=through<=min(agreement.ends,timezone.localdate()) or stage=='saldo' and through!=agreement.ends:
        raise ValueError('Indica una data ammissibile già trascorsa. Il saldo deve arrivare alla fine del periodo.')
    if Decimal(grant['amount'])<=0:
        raise ValueError('La concessione risulta revocata.')
    state=project_state(project,catalog); sources=source_map(catalog)
    occupied, accepted, pending, closing=prior_claims(agreement.source,previous)
    if closing:
        raise ValueError('Esiste già un saldo inviato o accolto.')
    if stage=='saldo' and pending:
        raise ValueError('Registra prima l’esito degli stati di avanzamento già inviati.')
    current={r['id'] for r in state['rows'] if r['award']==award}
    if occupied-current:
        raise ValueError('Ci sono quote già trasmesse poi ritirate. Registra l’esito o il ritiro autorizzato prima di proseguire.')
    if Decimal(grant['costs'])+Decimal(grant.get('project_reserved','0'))>Decimal(grant['amount']):
        raise ValueError('Imputazioni superiori all’importo concesso aggiornato.')
    if any(int(r['award'])==award for r in state['unclassified']):
        raise ValueError('Classifica le imputazioni originarie di questo finanziatore.')
    scoped=[]
    for row in state['rows']:
        src=sources.get((row['kind'],row['source_key']))
        if (src and src['ends']<=through.isoformat()) or (not src and row['award']==award):
            scoped.append(row)
    if any(r['errors'] for r in scoped if r['award']==award):
        raise ValueError('Risolvi le anomalie delle quote del finanziatore nel progetto.')
    limits=ceilings(agreement,scoped,sources)
    if limits['issues']:
        raise ValueError(' '.join(limits['issues']))
    expenses=[r for r in scoped if r['award']==award and r['id'] not in occupied]
    if not expenses and not (stage=='saldo' and accepted):
        raise ValueError('Nessuna nuova quota rendicontabile per il periodo selezionato.')
    if stage=='saldo' and any(row['award']==award and row['id'] not in occupied and row not in expenses for row in state['rows']):
        raise ValueError('Controlla le quote rimaste fuori dal saldo.')
    proofs=FundingEvidence.objects.filter(allocation_id__in=[r['id'] for r in expenses]).select_related('document').order_by('pk')
    by_row={};files={};sizes={}
    for proof in proofs:
        by_row.setdefault(proof.allocation_id,[]).append(str(proof.document_id))
        files[str(proof.document_id)]={'sha256':proof.document.sha256,'name':proof.document.original_name}
        sizes[str(proof.document_id)]=proof.document.size
    for row in expenses:
        if agreement.rules[str(row['budget_id'])]['proof'] and row['id'] not in by_row:
            raise ValueError(f'{row["label"]}: manca un giustificativo esterno richiesto dalla convenzione.')
    payload={'project':project.title,'funder':grant['funder'],'concession':grant['act_ref'],'reference':agreement.reference,
        'agreement':agreement.version,'stage':stage,'through':str(through),'deadline':str(agreement.deadline),
        'cap':grant['amount'],'received':grant['received'],'returned':grant.get('returned','0.00'),
        'rate':str(agreement.rate),'rules':agreement.rules,'clauses':agreement.clauses,
        'eligible':str(limits['eligible']),'funded_total':str(limits['funding']),'cap_rate':str(limits['maximum']),
        'accepted_sal':[packet for packet in accepted if packet['through']<=str(through)],
        'act':{'id':str(agreement.act_id),'sha256':agreement.act.sha256,'name':agreement.act.original_name},'files':files,
        'costs':[{**{k:r[k] for k in ROWS},'proofs':by_row.get(r['id'],[]),'settlements':r['settlements'],
                  'timesheet':r['timesheet'],'time_basis':r['time_basis']} for r in expenses],
        'requested':str(sum((Decimal(r['amount']) for r in expenses),Decimal(0)))}
    sizes[str(agreement.act_id)]=agreement.act.size
    payload['originals']=invoice_originals(member,payload,catalog,MAX_PACKAGE-sum(sizes.values()))
    for doc in {agreement.act_id:agreement.act,**{proof.document_id:proof.document for proof in proofs}}.values():
        verify_document(doc)
    return payload


def invoice_originals(member,payload,catalog,remaining):
    sources=source_map(catalog);originals={};size=0
    if remaining<0:
        raise ValueError('Fascicolo oltre 60 MB. Suddividi le quote tra stati di avanzamento.')
    for row in payload['costs']:
        key=row['source_key']
        if row['kind']!='invoice' or key in originals or not sources[('invoice',key)].get('has_xml'):
            continue
        data=execute(binding(member.organization_id),{'action':'original_xml','id':key,'actor':member.user.get_username()[:20]})
        content=base64.b64decode(data['xml'],validate=True);size+=len(content)
        if size>remaining:
            raise ValueError('Fascicolo oltre 60 MB inclusi gli originali XML.')
        originals[key]={'sha256':hashlib.sha256(content).hexdigest(),'content':data['xml']}
    return originals


def zip_package(file,org):
    payload=file.payload
    if fingerprint(payload)!=file.digest:
        raise ValueError('L’impronta del fascicolo non coincide.')
    public={**payload,'originals':{key:value['sha256'] for key,value in payload['originals'].items()}}
    output=io.BytesIO();data=io.StringIO(newline='')
    writer=csv.writer(data,delimiter=';')
    writer.writerow(['Quota','Voce','Origine','Tipo','ID origine','Importo EUR','Prima nota','Criterio','Saldata'])
    for row in payload['costs']:
        writer.writerow(map(csv_cell,(row[key] for key in ROWS)))
    with zipfile.ZipFile(output,'w',compression=zipfile.ZIP_DEFLATED) as archive:
        archive.writestr('spese.csv','\ufeff'+data.getvalue())
        archive.writestr('indice.json',json.dumps({**public,'sha256':file.digest},indent=2,ensure_ascii=False))
        annexes={payload['act']['id']:payload['act'],**payload['files']}
        for identifier,info in annexes.items():
            doc=get_object_or_404(documents(org),pk=identifier,sha256=info['sha256'])
            name=PurePath(info['name'].replace('\\','/')).name
            if name in ('','.','..'):
                name='documento'
            archive.writestr(f'allegati/{identifier}/{name}',verify_document(doc))
        for key,original in payload['originals'].items():
            archive.writestr(f'fatture/fattura-{int(key)}.xml',base64.b64decode(original['content'],validate=True))
    output.seek(0)
    return FileResponse(output,filename=f'fascicolo-{file.stage}-{file.pk}.zip',as_attachment=True)


def native_award(member, source):
    catalog=read_catalog(member)
    award=source.external_id
    grant=next((row for row in catalog['grant'] if int(row['id'])==award),None)
    if grant is None:
        raise ValueError('Contributo assente nel registro contabile.')
    config=binding(member.organization_id)
    journal=execute(config,{'action':'grants','actor':member.user.get_username()[:20]})
    grant={**grant,'project_reserved':str(award_usage(member.organization_id).get(award,Decimal(0)))}
    changes=[row for row in journal['changes'] if int(row['award'])==award]
    returns=[row for row in journal['returns'] if int(row['award'])==award]
    installments=[row for row in journal['parts'] if int(row['award'])==award]
    return catalog,grant,changes,returns,installments,journal['treasury']


def package_event(member, package, current, values, grant, catalog):
    event=last_status(package)
    status=values['status']
    allowed={None:('sent',),'sent':('accepted','rejected','withdrawn'),'accepted':('withdrawn',)}
    if status not in allowed.get(event.status if event else None,()):
        raise ValueError('Passaggio di stato non disponibile.')
    earliest=event.date if event else timezone.localtime(package.created_at).date()
    if not earliest<=values['date']<=timezone.localdate():
        raise ValueError('Data effettiva incoerente con la preparazione o l’esito precedente.')
    if status in ('rejected','withdrawn') and not values['note']:
        raise ValueError('Indica la richiesta di integrazione o il motivo del ritiro autorizzato.')
    verify_document(values['evidence'])
    if status=='sent':
        if not current or package.agreement_id!=current.pk:
            raise ValueError('Prepara un fascicolo con la convenzione corrente.')
        fresh=live_package(member,current,grant,catalog,package.stage,package.through,package.pk)
        fresh['attempt']=package.payload['attempt']
        if fingerprint(fresh)!=package.digest:
            raise ValueError('Dati aggiornati dopo la preparazione. Genera e scarica un nuovo fascicolo.')
    return FundingOutcome.objects.create(package=package,author=member.user,**{
        key:values[key] for key in ('status','date','reference','note','evidence')
    })


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def funding(request, organization_id, project_id, award_id):
    member=membership_for(request,organization_id)
    org=member.organization
    project=get_object_or_404(CulturalProject,organization=org,pk=project_id)
    source=get_object_or_404(project.sources,kind='grant',external_id=award_id)
    agreements=source.agreements.select_related('act').order_by('-version')
    packets=FundingPackage.objects.filter(agreement__source=source).select_related('agreement').prefetch_related(
        Prefetch('outcomes',queryset=FundingOutcome.objects.select_related('evidence').order_by('pk'))
    )
    if request.method=='GET' and 'download' in request.GET:
        identifier=forms.IntegerField(min_value=1,max_value=2**63-1)
        try:
            packet=get_object_or_404(packets,pk=identifier.clean(request.GET['download']))
            return zip_package(packet,org)
        except ValidationError:
            return HttpResponse('Fascicolo non valido.',status=400)
        except ValueError as exc:
            return HttpResponse(str(exc),status=409)
    owner=member.role=='owner'
    if request.method=='POST' and not owner:
        return HttpResponseForbidden()
    action=request.POST.get('action') if request.method=='POST' else None
    catalog=grant=None
    changes=returns=installments=accounts=[]
    error=''
    current=agreements.first()
    form_types={'convention':ConventionForm,'change':ChangeForm,'return':ReturnForm,'reverse':ReverseForm,
                'attach':AttachForm,'prepare':PackageForm,'outcome':OutcomeForm}

    def make_forms():
        options={'convention':{'org':org,'project':project,'current':current},'change':{'org':org},
                 'return':{'org':org,'accounts':accounts},'reverse':{'org':org,'returns':returns},
                 'attach':{'org':org,'source':source},'outcome':{'org':org}}
        return {key:form(request.POST if action==key else None,auto_id=f'{key}_%s',**options.get(key,{}))
                for key,form in form_types.items()}

    if request.method=='POST':
        try:
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                check_owner(member)
                get_object_or_404(project.sources,pk=source.pk,kind='grant',external_id=award_id)
                project.refresh_from_db()
                current=agreements.all().first()
                if request.POST.get('version')!=str(current.version if current else 0):
                    raise ValueError('La convenzione è cambiata. Ricarica la pagina.')
                catalog,grant,changes,returns,installments,accounts=native_award(member,source)
                forms_by_action=make_forms()
                if action not in forms_by_action:
                    raise ValueError('Operazione non disponibile.')
                values=clean(forms_by_action[action])
                if action=='convention':
                    if request.POST.get('revision')!=str(project.revision):
                        raise ValueError('Il progetto è cambiato. Ricarica la pagina.')
                    verify_document(values['evidence'])
                    if current and (current.act_id==values['evidence'].pk or current.reference==values['reference']):
                        raise ValueError('Indica l’atto modificativo con nuovi estremi e il relativo documento.')
                    item=FundingAgreement.objects.create(source=source,version=current.version+1 if current else 1,
                        act=values['evidence'],author=member.user,**{key:values[key] for key in
                        ('reference','starts','ends','deadline','rate','portal','clauses','rules')})
                    target=item.pk
                elif action=='attach':
                    verify_document(values['evidence'])
                    evidence,_=FundingEvidence.objects.get_or_create(allocation=values['allocation'],document=values['evidence'],
                        defaults={'author':member.user})
                    target=evidence.pk
                elif action in ('change','return','reverse'):
                    verify_document(values['evidence'])
                    key=uuid.UUID(request.POST.get('key',''))
                    command={'action':{'change':'grant_change','return':'grant_return','reverse':'grant_return_reverse'}[action],
                        'award':award_id,'actor':member.user.get_username()[:20],'key':str(key),
                        'date':str(values['date']),'evidence':str(values['evidence'].pk)}
                    for field in ('amount','reference','treasury','due','reason'):
                        if values.get(field) is not None:
                            command[field]=str(values[field])
                    if action=='reverse':
                        command['return']=values['payment']
                    execute(binding(org.pk),command)
                    target=award_id
                elif action=='prepare':
                    if current is None:
                        raise ValueError('Registra prima la convenzione.')
                    stage,through=values['stage'],values['through']
                    payload=live_package(member,current,grant,catalog,stage,through)
                    payload['attempt']=1+packets.filter(agreement=current,stage=stage,through=through,
                        outcomes__status__in=('rejected','withdrawn')).count()
                    packet,_=FundingPackage.objects.get_or_create(agreement=current,digest=fingerprint(payload),
                        defaults={'stage':stage,'through':through,'author':member.user,'payload':payload})
                    target=packet.pk
                else:
                    raw=request.POST.get('packet','')
                    if not raw.isascii() or not raw.isdigit() or len(raw)>18:
                        raise ValueError('Identificativo fascicolo non valido.')
                    packet=get_object_or_404(packets,pk=int(raw))
                    target=package_event(member,packet,current,values,grant,catalog).pk
                actor_audit(member,'funding.'+action,target)
            return redirect(request.path)
        except (ValueError,TimeoutExpired,OSError,Http404) as exc:
            error=str(exc)
    else:
        try:
            catalog,grant,changes,returns,installments,accounts=native_award(member,source)
        except (ValueError,TimeoutExpired,OSError,Http404) as exc:
            error=f'Fonti contabili non disponibili. {exc}'.strip()
    packets=list(packets.order_by('-pk'))
    for packet in packets:
        packet.last=last_status(packet)
    rows=[row for row in project_state(project,catalog)['rows'] if row['award']==award_id] if catalog else []
    if grant:
        grant['net_received']=Decimal(grant['received'])-Decimal(grant.get('returned','0'))
        grant['return_due']=max(grant['net_received']-Decimal(grant['amount']),Decimal(0))
        identifiers={uuid.UUID(value) for row in changes+returns for value in
                     (row['evidence'],row.get('reverse_evidence')) if value}
        archive=documents(org).in_bulk(identifiers)
        for row in changes+returns:
            row['proof']=archive.get(uuid.UUID(row['evidence']))
            if row.get('reverse_evidence'):
                row['reverse_proof']=archive.get(uuid.UUID(row['reverse_evidence']))
    return render(request,'core/funding.html',{'org':org,'project':project,'owner':owner,'grant':grant,
        'current':current,'agreements':agreements,'changes':changes,'returns':returns,'installments':installments,
        'packets':packets,'rows':rows,'forms':make_forms() if owner and grant else {},
        'key':uuid.uuid4(),'action':action,'error':error},status=400 if action and error else 200)
