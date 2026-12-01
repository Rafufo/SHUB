import calendar
import csv
import hashlib
import uuid
from collections import Counter
from datetime import date, timedelta
from decimal import Decimal
from subprocess import TimeoutExpired

from django import forms
from django.db import IntegrityError, transaction
from django.db.models import Max
from django.http import Http404, HttpResponse, HttpResponseForbidden
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import AccountingNotLinked, membership_for, session_required
from .agenda import csv_cell
from .annual_projection import fingerprint
from .closing_adjustments import check_owner
from .finance import binding, execute
from .fiscal import clean
from .models import AnnualFiling, Assembly, AssemblyPresence, AssemblyResolution, AuditEvent, DocumentVersion, GovernanceBody, Organization

CTS = 'https://www.lavoro.gov.it/documenti-e-norme/normative/Documents/2017/Decreto-legislativo-03072017-n-117-Codice-del-Terzo-settore.pdf'
DATE = forms.DateInput(format='%Y-%m-%d',attrs={'type':'date'})
DATETIME = forms.DateTimeInput(format='%Y-%m-%dT%H:%M',attrs={'type':'datetime-local','step':60})
ACTIONS = {'apply':'Registra domanda','decide':'Delibera ammissione o rigetto','notify':'Registra comunicazione',
           'appeal':'Registra domanda di riesame','review':'Delibera sul riesame','leave':'Registra cessazione'}
OUTCOMES = {'pending':'In istruttoria','admitted':'Ammessa','refused':'Respinta'}
EXIT = {'resigned':'Recesso','excluded':'Esclusione','deceased':'Decesso'}


def register(member):
    return execute(binding(member.organization_id),dict(action='member_register',actor=member.user.get_username()[:20]))


def period_on(person, day):
    iso = day.isoformat()
    return next((t for t in reversed(person['terms']) if t['starts'] <= iso and (not t['ends'] or iso < t['ends'])),None)


def shift_month(day, months):
    year, month = divmod(day.year*12 + day.month - 1 + months,12)
    return date(year,month+1,min(day.day,calendar.monthrange(year,month+1)[1]))


def documents(org):
    return DocumentVersion.objects.filter(document__organization=org).select_related('document')


def actor_audit(member, action, target):
    AuditEvent.objects.create(organization_id=member.organization_id,actor=member.user,action=action,target=str(target))


class MemberForm(forms.Form):
    date = forms.DateField(label='Data effettiva',widget=DATE)
    reference = forms.CharField(label='Estremi del documento o comunicazione',max_length=200)
    confirmed = forms.BooleanField(label='Confermo la registrazione e la data effettiva.')

    def __init__(self, *args, action, **kwargs):
        super().__init__(*args, **kwargs)
        if action == 'apply':
            self.fields.update(name=forms.CharField(label='Nome e cognome o denominazione',max_length=50),
                tax=forms.RegexField(r'^(?:[0-9]{11}|[a-zA-Z0-9]{16})$',label='Codice fiscale'),
                category=forms.CharField(max_length=50,label='Categoria per le quote'))
        elif action in ('decide','review'):
            self.fields.update(outcome=forms.ChoiceField(label='Esito',choices=[('admitted','Ammetti'),('refused','Respingi')]),
                               reason=forms.CharField(label='Motivazione',max_length=500))
        elif action == 'leave':
            self.fields['kind'] = forms.ChoiceField(label='Cessazione',choices=EXIT.items())


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def members(request, organization_id):
    member = membership_for(request,organization_id)
    org, today = member.organization, timezone.localdate()
    if request.method == 'POST' and member.role != 'owner':
        return HttpResponseForbidden()
    action = request.POST.get('action') or request.GET.get('azione','apply')
    if action not in ACTIONS:
        raise Http404
    form = MemberForm(request.POST or None,action=action,initial={'date':today})
    error, status = '', 200
    try:
        data = register(member)
    except AccountingNotLinked:
        raise
    except (Http404,ValueError,OSError,TimeoutExpired):
        return render(request,'core/operations_unavailable.html',{'org':org},status=503)
    revision = fingerprint(data)
    selected = None
    group = 'members' if action == 'leave' else 'applications'
    if action != 'apply':
        identifier = request.POST.get('target') or request.GET.get('id','')
        selected = next((row for row in data[group] if str(row['id']) == identifier),None)
        if not selected:
            raise Http404
    if request.method == 'POST':
        try:
            values = clean(form)
            if values['date'] > today:
                raise ValueError('Indicare una data effettiva.')
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                check_owner(member)
                if request.POST.get('revision') != fingerprint(register(member)):
                    raise ValueError('Il registro è cambiato. Ricarica la pagina.')
                key = str(uuid.UUID(request.POST.get('command','')))
                values['date'] = str(values['date']); values.pop('confirmed')
                values.update(action='member_'+action,key=key,actor=member.user.get_username()[:20])
                if selected:
                    values['member' if action=='leave' else 'application'] = selected['id']
                result = execute(binding(org.pk),values)
                actor_audit(member,'members.'+action,result.get('id',result.get('member')))
            return redirect(request.path)
        except (ValueError,OSError,TimeoutExpired) as exc:
            error, status = str(exc), 400
    for person in data['members']:
        person['current'] = period_on(person,today)
        for term in person['terms']:
            term['exit_label'] = EXIT.get(term['exit_kind'],'')
    if request.GET.get('export') == 'csv' and request.method == 'GET':
        response = HttpResponse(content_type='text/csv; charset=utf-8',headers={'Content-Disposition':'attachment; filename="libro-soci.csv"'})
        response.write('\ufeff')
        writer = csv.writer(response,delimiter=';')
        writer.writerow(['Numero socio','Nominativo','Codice fiscale','Categoria','Ammissione','Estremi','Cessazione','Tipo','Estremi cessazione'])
        for person in data['members']:
            for term in person['terms']:
                writer.writerow(map(csv_cell,[person['id'],person['name'],person['tax'],term['category'],term['starts'],term['admission_ref'],
                                               term['ends'],term['exit_label'],term['exit_ref']]))
        return response
    for application in data['applications']:
        application['label'] = OUTCOMES[application['appeal_outcome'] or application['status']]
        if application['status'] in ('pending','refused') and not application['notified']:
            application['notification_due'] = date.fromisoformat(application['received'])+timedelta(days=60)
        if application['status'] == 'refused' and application['notified'] and not application['appeal']:
            application['appeal_due'] = date.fromisoformat(application['notified'])+timedelta(days=60)
    return render(request,'core/members.html',{'org':org,'owner':member.role=='owner','rows':data,'action':action,'form':form,
        'label':ACTIONS[action],'error':error,'revision':revision,'target':selected,'command':request.POST.get('command') or uuid.uuid4(),'source':CTS},status=status)


class AssemblyForm(forms.ModelForm):
    confirmed = forms.BooleanField(label='Confermo le regole applicabili a questa convocazione secondo lo statuto.')

    class Meta:
        model = Assembly
        fields = ['title','starts','place','notice','statute','voting_months','proxy_limit','quorum']
        widgets = {'starts':DATETIME}
        labels = {'title':'Assemblea','starts':'Convocazione (ora italiana)','place':'Luogo o modalità di partecipazione',
                  'notice':'Estremi della convocazione e ordine del giorno','statute':'Articolo statutario e convocazione',
                  'voting_months':'Mesi di iscrizione richiesti per il voto','proxy_limit':'Massimo di deleghe per socio',
                  'quorum':'Quorum costitutivo (% degli aventi diritto)'}

    def __init__(self,*args,body=None,**kwargs):
        super().__init__(*args,**kwargs)
        if body:
            self.initial['statute']=body.statute
            for field in ('voting_months','proxy_limit'):
                self.fields[field].widget=forms.HiddenInput()
                self.fields[field].disabled=True
                self.initial[field]=0

    def clean(self):
        data = super().clean()
        if not 0 <= data.get('quorum',0) <= 100 or data.get('voting_months',0) > 120:
            raise forms.ValidationError('Controlla quorum e durata dell’iscrizione.')
        if data.get('starts') and not 2000<=data['starts'].year<=2099:
            raise forms.ValidationError('Anno di convocazione non valido.')
        return data


class PresenceForm(forms.Form):
    person = forms.TypedChoiceField(label='Socio avente diritto',coerce=int)
    proxy = forms.TypedChoiceField(label='Delegato presente (facoltativo)',coerce=int,required=False,empty_value=None)
    reference = forms.CharField(label='Estremi della delega scritta',max_length=200,required=False)

    def __init__(self, *args, eligible, present, proxies=True, **kwargs):
        super().__init__(*args, **kwargs)
        self.fields['person'].label='Socio avente diritto' if proxies else 'Componente con diritto di voto'
        self.fields['person'].choices=[('', 'Seleziona'),*((r['id'],r['name']) for r in eligible if r['id'] not in present)]
        self.fields['proxy'].choices=[('', 'Presenza diretta'),*((r['id'],r['name']) for r in eligible if r['id'] in present and not present[r['id']])]
        if not proxies:
            self.fields['proxy'].widget=forms.HiddenInput()
            self.fields['proxy'].choices=[('','Presenza diretta')]
            self.fields['reference'].widget=forms.HiddenInput()


class MotionForm(forms.ModelForm):
    annual_filing=forms.ChoiceField(required=False,label='Bilancio PDF in votazione')

    class Meta:
        model = AssemblyResolution
        fields = ['title','text','majority','base','strict','yes','no','abstain']
        labels = {'title':'Punto all’ordine del giorno','text':'Testo della proposta','majority':'Soglia di approvazione (%)',
                  'base':'Base di calcolo','strict':'Occorre superare la soglia','yes':'Favorevoli','no':'Contrari','abstain':'Astenuti'}
        widgets = {'text':forms.Textarea(attrs={'rows':3})}

    def __init__(self,*args,event=None,**kwargs):
        super().__init__(*args,**kwargs)
        if event is None or event.body_id and event.body.kind!='board':
            del self.fields['annual_filing']
        else:
            filings=AnnualFiling.objects.filter(organization=event.organization,approval_date__isnull=True,
                year__lt=timezone.localtime(event.starts).year).exclude(report_pdf=b'').order_by('-year')
            self.filings={}
            choices=[('','Seleziona se stai votando un bilancio')]
            for row in filings:
                digest=hashlib.sha256(row.report_pdf).hexdigest()
                key=f'{row.pk}:{digest}'
                self.filings[key]=row
                choices.append((key,f'Esercizio {row.year} · Modello {row.schema} · {digest[:12]}'))
            self.fields['annual_filing'].choices=choices

    def clean_annual_filing(self):
        return self.filings.get(self.cleaned_data['annual_filing'])

    def clean_majority(self):
        amount = self.cleaned_data['majority']
        if not 0 < amount <= 100:
            raise forms.ValidationError('Indica una percentuale tra 0 e 100.')
        return amount


class MinutesForm(forms.Form):
    chair = forms.CharField(label='Presidente dell’assemblea',max_length=150)
    secretary = forms.CharField(label='Segretario verbalizzante',max_length=150)
    proceedings = forms.CharField(label='Svolgimento e osservazioni',max_length=8000,widget=forms.Textarea(attrs={'rows':4}))
    confirmed = forms.BooleanField(label='Confermo il verbale e i risultati. Salva nel libro delle assemblee.')


def electorate(assembly, rows):
    day = timezone.localtime(assembly.starts).date()
    result = []
    for person in rows:
        term = period_on(person,day)
        if term and shift_month(date.fromisoformat(term['starts']),assembly.voting_months) <= day:
            result.append({'id':person['id'],'name':person['name'],'admitted':term['starts']})
    return result


def resolution_result(motion, represented, eligible):
    denominator = {'represented':represented,'cast':motion.yes+motion.no,'eligible':eligible}[motion.base]
    left, right = motion.yes*100, motion.majority*denominator
    passed = denominator > 0 and (left > right if motion.strict else left >= right)
    result={'id':motion.pk,'title':motion.title,'text':motion.text,'yes':motion.yes,'no':motion.no,'abstain':motion.abstain,
            'majority':str(motion.majority),'base':motion.get_base_display(),'strict':motion.strict,'passed':passed}
    if motion.annual_filing_id:
        result['annual']={'id':motion.annual_filing_id,'year':motion.annual_filing.year,'sha256':motion.approved_pdf_digest}
    return result


def meeting_electorate(event, member):
    day=timezone.localtime(event.starts).date()
    if event.body_id:
        from .governance import active_mandates
        holders=active_mandates(event.body.mandates.all(),day).filter(votes=True).order_by('name','pk')
        return [{'id':row.pk,'name':row.name,'admitted':str(row.starts),'role':row.role} for row in holders],0
    rows=register(member)['members']
    enrolled=sum(bool(period_on(person,day)) for person in rows)
    return electorate(event, rows),min(event.proxy_limit,3 if enrolled<500 else 5)


def meeting_revision(people, present, motions):
    return fingerprint([people,present,[(m.pk,m.title,m.text,m.yes,m.no,m.abstain,m.base,m.majority,m.strict,m.approved_pdf_digest)
                                       for m in motions]])


def export_book(group, body):
    response=HttpResponse('\ufeff',content_type='text/csv; charset=utf-8')
    response['Content-Disposition']=f'attachment; filename="libro-{body.pk if body else "assemblee"}.csv"'
    writer=csv.writer(response,delimiter=';')
    writer.writerow(['Numero','Data e ora','Riunione','Costituita','Delibera','Testo','Esito','Impronta del verbale'])
    entries=group.filter(serial__isnull=False).order_by('serial')
    for event in entries:
        data=event.snapshot
        if fingerprint(data)!=event.digest:
            return HttpResponse('Integrità del verbale non verificata.',status=409)
        for motion in data['motions'] or [{}]:
            writer.writerow(map(csv_cell,[event.serial,data['starts'],data['title'],
                'Sì' if data['constituted'] else 'No',motion.get('title'),motion.get('text'),
                ('Approvata' if motion['passed'] else 'Respinta') if motion else '',event.digest]))
    return response


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def assemblies(request,organization_id,assembly_id=None):
    member = membership_for(request,organization_id)
    org = member.organization
    if request.method=='POST' and member.role!='owner':
        return HttpResponseForbidden()
    group = Assembly.objects.filter(organization=org).select_related('body','signed').order_by('-starts','-pk')
    selected = get_object_or_404(group,pk=assembly_id) if assembly_id else None
    body=selected.body if selected else None
    if not selected and request.GET.get('organo'):
        try:
            body_id=forms.IntegerField(min_value=1,max_value=2**63-1).clean(request.GET['organo'])
        except forms.ValidationError as exc:
            raise Http404 from exc
        body=get_object_or_404(GovernanceBody,organization=org,pk=body_id)
    group=group.filter(body=body)
    if request.method=='GET' and not selected and request.GET.get('registro')=='csv':
        return export_book(group,body)
    if request.GET.get('verbale') == '1' and request.method == 'GET':
        if not selected or not selected.serial:
            raise Http404
        if fingerprint(selected.snapshot)!=selected.digest:
            return HttpResponse('Integrità del verbale non verificata.',status=409)
        return render(request,'core/assembly_minutes.html',{'assembly':selected,'org':org,'data':selected.snapshot})
    action = request.POST.get('action','')
    draft = selected and not selected.serial
    error = ''
    people, present, motions = [], {}, []
    if draft:
        try:
            people,_ = meeting_electorate(selected,member)
            present = dict(selected.presences.values_list('member','proxy'))
            motions = list(selected.motions.select_related('annual_filing').defer('annual_filing__report_pdf').order_by('pk'))
        except (Http404,ValueError,OSError,TimeoutExpired):
            error = 'Non è possibile verificare gli aventi diritto.'
    revision = meeting_revision(people,present,motions)
    new = AssemblyForm(request.POST if action=='create' else None,body=body)
    attendance = PresenceForm(request.POST if action=='presence' else None,eligible=people,present=present,proxies=not body)
    motion = MotionForm(request.POST if action=='motion' else None,event=selected)
    minutes = MinutesForm(request.POST if action=='finalize' else None)
    signed = forms.ModelChoiceField(queryset=documents(org),label='Verbale firmato in archivio')
    if request.method=='POST' and not error:
        try:
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                check_owner(member)
                if action=='create' and not selected:
                    clean(new)
                    event = new.save(commit=False);event.organization=org;event.body=body;event.save()
                    actor_audit(member,'assembly.created',event.pk)
                    return redirect('operations-assembly',organization_id=org.pk,assembly_id=event.pk)
                if not selected:
                    raise Http404
                event = get_object_or_404(group.select_for_update(of=('self',)),pk=selected.pk)
                if action=='signed' and event.serial and not event.signed_id:
                    from .sdi import bytes_from_archive
                    event.signed = signed.clean(request.POST.get('document'))
                    bytes_from_archive(event.signed,event.signed.size)
                    event.save(update_fields=['signed'])
                elif not event.serial:
                    people,limit = meeting_electorate(event,member)
                    present = dict(event.presences.values_list('member','proxy'))
                    motions = list(event.motions.select_related('annual_filing').defer('annual_filing__report_pdf').order_by('pk'))
                    if request.POST.get('revision')!=meeting_revision(people,present,motions):
                        raise ValueError('Presenze, aventi diritto o votazioni aggiornati. Ricarica la pagina.')
                    if action=='presence':
                        form = PresenceForm(request.POST,eligible=people,present=present,proxies=not body);values=clean(form)
                        if motions:
                            raise ValueError('Rimuovi le votazioni prima di correggere le presenze.')
                        if values['proxy'] and (not values['reference'] or list(present.values()).count(values['proxy']) >= limit):
                            raise ValueError('Serve la delega scritta e il delegato deve rispettare il limite dichiarato.')
                        AssemblyPresence.objects.create(assembly=event,member=values['person'],proxy=values['proxy'],proxy_reference=values['reference'])
                    elif action=='remove_presence':
                        target=forms.IntegerField(min_value=1).clean(request.POST.get('target'))
                        if motions or target in present.values():
                            raise ValueError('Rimuovi prima votazioni e deleghe collegate.')
                        event.presences.filter(member=target).delete()
                    elif action=='motion':
                        motion=MotionForm(request.POST,event=event)
                        values=clean(motion)
                        if not present or sum(values[key] for key in ('yes','no','abstain')) != len(present):
                            raise ValueError('I voti devono coincidere con i presenti e i rappresentati.')
                        row=motion.save(commit=False);row.assembly=event
                        filing=values.get('annual_filing')
                        if filing:
                            row.annual_filing=filing
                            row.approved_pdf_digest=hashlib.sha256(filing.report_pdf).hexdigest()
                        row.save()
                    elif action=='remove_motion':
                        event.motions.filter(pk=forms.IntegerField(min_value=1).clean(request.POST.get('target'))).delete()
                    elif action=='finalize':
                        values=clean(minutes)
                        eligible = {p['id']:p for p in people}
                        if event.starts > timezone.now() or not eligible.keys() >= present.keys():
                            raise ValueError('Attendi la convocazione e verifica nuovamente gli aventi diritto.')
                        quorum = bool(people and present and len(present)*100 >= Decimal(event.quorum)*len(people))
                        if not quorum and motions:
                            raise ValueError('Quorum insufficiente. Rimuovi le votazioni per registrare il verbale di mancata costituzione.')
                        event.chair,event.secretary,event.proceedings=(values[k] for k in ('chair','secretary','proceedings'))
                        event.serial=(group.aggregate(n=Max('serial'))['n'] or 0)+1
                        event.snapshot={'title':event.title,'starts':timezone.localtime(event.starts).isoformat(),'place':event.place,
                            'notice':event.notice,'statute':event.statute,'chair':event.chair,'secretary':event.secretary,'proceedings':event.proceedings,
                            'quorum':str(event.quorum),'constituted':quorum,'electorate':len(people),'eligible':people,
                            'participants':[{**eligible[r.member],'proxy_name':eligible[r.proxy]['name'] if r.proxy else '',
                                             'reference':r.proxy_reference} for r in event.presences.order_by('pk')],
                            'motions':[resolution_result(m,len(present),len(people)) for m in motions]}
                        if body:
                            event.snapshot['body']=body.name
                        event.digest=fingerprint(event.snapshot);event.save()
                    else:
                        raise ValueError('Operazione non disponibile.')
                else:
                    raise ValueError('Il verbale è già repertoriato.')
                actor_audit(member,'assembly.'+action,event.pk)
            return redirect(request.path)
        except (forms.ValidationError,ValueError,IntegrityError,Http404,OSError,TimeoutExpired) as exc:
            error = str(exc) or 'Assemblea o fonte indisponibile.'
    observed = {r['id']:r['name'] for r in people}
    return render(request,'core/assemblies.html',{'org':org,'owner':member.role=='owner','group':group[:100],'assembly':selected,
        'body':body,
        'eligible':people,'presences':[(i,observed.get(i,i),observed.get(p,p)) for i,p in present.items()],
        'motions':[resolution_result(m,len(present),len(people)) for m in motions],'revision':revision,'new':new,'attendance':attendance,
        'motion':motion,'minutes':minutes,'documents':signed.queryset,'error':error,'action':action},status=400 if error and request.method=='POST' else 200)
