import csv
import io
import json
import zipfile
from datetime import date

from django import forms
from django.db import IntegrityError, transaction
from django.db.models import Max, Q
from django.http import FileResponse, Http404, HttpResponse, HttpResponseForbidden
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import membership_for, session_required
from .agenda import csv_cell
from .annual_projection import fingerprint
from .closing_adjustments import check_owner
from .fiscal import clean
from .member_operations import DATE, actor_audit, documents, shift_month
from .models import Organization, PublicAdministration, PublicAppointment, PublicAppointmentEvent, PublicAppointmentFile
from .sdi import bytes_from_archive

RULES = 'Art. 15 D.Lgs. 33/2013 · Art. 53, c. 14, D.Lgs. 165/2001'
SOURCE = 'https://www.anticorruzione.it/documents/91439/5b5f342c-9896-7d8e-4746-773f94fa36f7'
PORTAL = 'https://www.perlapa.gov.it/'
FIELDS = {'public_act':'atto','public_cv':'curriculum','public_statement':'attestazione-conflitto'}


class AdministrationForm(forms.ModelForm):
    ipa=forms.RegexField(r'^[a-zA-Z0-9_-]{2,26}$',label='Codice IPA dell’amministrazione')
    confirmed=forms.BooleanField(label='Confermo che lo spazio appartiene a una pubblica amministrazione.')

    class Meta:
        model=PublicAdministration
        fields=['ipa','office']
        labels={'office':'Ufficio responsabile'}


class AppointmentForm(forms.ModelForm):
    tax_code=forms.RegexField(r'^(?:[a-zA-Z0-9]{16}|[0-9]{11})$',required=False,label='Codice fiscale per la comunicazione riservata')
    confirmed=forms.BooleanField(label='Confermo l’applicabilità dell’art. 15 e la verifica di dati personali e allegati destinati alla pubblicazione.')

    class Meta:
        model=PublicAppointment
        fields=['appointee','tax_code','title','reason','act','awarded','starts','ends','compensation','other_positions',
                'public_act','public_cv','public_statement']
        labels={'appointee':'Consulente o collaboratore esterno','title':'Oggetto dell’incarico','reason':'Ragione e motivazione',
                'act':'Estremi del provvedimento','awarded':'Data del conferimento','starts':'Decorrenza','ends':'Cessazione (se nota)',
                'compensation':'Compenso lordo previsto (€)','other_positions':'Cariche rilevanti e attività professionali, oppure esito negativo',
                'public_act':'Versione pubblicabile del provvedimento','public_cv':'Curriculum nella versione pubblicabile',
                'public_statement':'Versione pubblicabile dell’attestazione di verifica del conflitto di interessi'}
        widgets={name:DATE for name in ('awarded','starts','ends')}

    def __init__(self,*args,org,**kwargs):
        super().__init__(*args,**kwargs)
        source=documents(org).filter(original_name__iendswith='.pdf')
        for field in FIELDS:
            self.fields[field].queryset=source
            self.fields[field].label_from_instance=lambda row:f'{row.document.title} · {row.original_name}'
        self.fields['public_act'].widget.attrs['data-document-profile']='pa_act'

    def clean(self):
        data=super().clean()
        if self.errors:
            return data
        if not data['awarded']<=data['starts'] or data['awarded']>timezone.localdate() or (
                data['ends'] and data['ends']<data['starts']) or data['compensation']<0:
            raise forms.ValidationError('Controlla sequenza delle date e compenso.')
        if len({data[name].pk for name in FIELDS})!=3:
            raise forms.ValidationError('Seleziona provvedimento, CV e attestazione distinti.')
        data['tax_code']=data['tax_code'].upper()
        return data


class ReportForm(forms.Form):
    kind=forms.ChoiceField(label='Tipo di riscontro',choices=PublicAppointmentEvent._meta.get_field('kind').choices)
    day=forms.DateField(label='Data effettiva',widget=DATE)
    reference=forms.CharField(label='Protocollo, identificativo o motivo',max_length=180)
    url=forms.URLField(label='Pagina istituzionale o collegamento PerlaPA pubblico',max_length=500,required=False,assume_scheme='https')
    evidence=forms.ModelChoiceField(label='Riscontro già archiviato',queryset=None)
    confirmed=forms.BooleanField(label='Attesto che il riscontro riguarda questa versione e il canale indicato.')

    def __init__(self,*args,org,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['evidence'].queryset=documents(org)
        self.fields['evidence'].label_from_instance=lambda row:f'{row.document.title} · {row.original_name}'
        self.fields['evidence'].widget.attrs['data-document-profile']='pa_receipt'

    def clean(self):
        data=super().clean()
        if data.get('kind')=='published' and not (data.get('url') or '').startswith('https://'):
            self.add_error('url','Indica il collegamento HTTPS alla pubblicazione.')
        return data


def make_file(member,appointment):
    admin=appointment.administration
    data={name:str(getattr(appointment,name)) for name in ('appointee','tax_code','title','reason','act','awarded','starts','compensation','other_positions')}
    data.update(ends=str(appointment.ends or ''),deadline=shift_month(appointment.awarded,3).isoformat(),
        until=shift_month(appointment.ends,36).isoformat() if appointment.ends else '',administration=admin.organization.name,
        ipa=admin.ipa,office=admin.office,rules=RULES,documents={})
    for field,label in FIELDS.items():
        document=getattr(appointment,field)
        if not bytes_from_archive(document,document.size).startswith(b'%PDF-'):
            raise ValueError(f'Il file {label} non è un PDF riconoscibile.')
        data['documents'][label]={'id':str(document.pk),'sha256':document.sha256}
    number=(appointment.files.aggregate(v=Max('number'))['v'] or 0)+1
    return appointment.files.create(number=number,revision=appointment.revision,data=data,owner=member.user,digest=fingerprint(data))


def status_for(file):
    events=sorted(file.events.all(),key=lambda e:(e.day,e.pk)) if file else []
    communication=publication=None
    for event in events:
        if event.kind=='published':
            publication=event
        elif event.kind=='withdrawn':
            publication=None
        elif event.kind=='communicated':
            communication=event
        elif event.kind=='rejected':
            communication=None
    return communication,publication


def archive_file(file,format,org):
    if fingerprint(file.data)!=file.digest:
        raise ValueError('La versione non supera il controllo di integrità.')
    if format not in ('pubblico','perlapa'):
        raise Http404
    fields={key:value for key,value in file.data.items() if key not in ('tax_code','documents')}
    output=io.BytesIO()
    with zipfile.ZipFile(output,'w',compression=zipfile.ZIP_DEFLATED) as archive:
        if format=='pubblico':
            archive.writestr('incarico.json',json.dumps({**fields,'versione':file.number},indent=2,ensure_ascii=False))
            for label,source in file.data['documents'].items():
                doc=get_object_or_404(documents(org),pk=source['id'],sha256=source['sha256'])
                archive.writestr(f'{label}.pdf',bytes_from_archive(doc,doc.size))
        else:
            fields['tax_code']=file.data['tax_code']
            report=io.StringIO(newline='');writer=csv.writer(report,delimiter=';')
            writer.writerow(fields);writer.writerow(map(csv_cell,fields.values()))
            archive.writestr('incarico-riservato.csv','\ufeff'+report.getvalue())
            archive.writestr('istruzioni.txt','Usare i dati per la compilazione assistita in PerlaPA. Registrare il protocollo e la ricevuta dopo la comunicazione.')
        archive.writestr('versione.txt',f'SHUB, fascicolo {file.number}\nSHA-256 {file.digest}\n')
    output.seek(0)
    return FileResponse(output,filename=f'incarico-{file.appointment_id}-v{file.number}-{format}.zip',as_attachment=True)


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def pa_appointments(request,organization_id,appointment_id=None):
    member=membership_for(request,organization_id);org=member.organization;owner=member.role=='owner'
    if request.method=='POST' and not owner:
        return HttpResponseForbidden()
    admin=PublicAdministration.objects.filter(organization=org).first()
    items=admin.appointments.order_by('-awarded','-pk') if admin else PublicAppointment.objects.none()
    item=get_object_or_404(items,pk=appointment_id) if appointment_id else None
    data=request.POST;action=data.get('action','');error=''
    configuration=AdministrationForm(data if action=='activate' else None,instance=admin)
    form=AppointmentForm(data if action in ('create','save') else None,org=org,instance=item)
    event=ReportForm(data if action=='event' else None,org=org,initial={'day':timezone.localdate()})
    files=item.files.prefetch_related('events__evidence__document').order_by('-number') if item else PublicAppointmentFile.objects.none()
    current=files.filter(revision=item.revision).first() if item else None
    if request.method=='GET' and request.GET.get('pack'):
        identifier=forms.IntegerField(min_value=1,max_value=2**63-1)
        try:
            file=get_object_or_404(files,pk=identifier.clean(request.GET.get('version')))
            return archive_file(file,request.GET['pack'],org.pk)
        except (ValueError,forms.ValidationError) as exc:
            return HttpResponse(str(exc),status=409)
    if action:
        try:
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk);check_owner(member)
                if action=='activate' and not admin and not item:
                    clean(configuration);result=configuration.save(commit=False);result.organization=org;result.save()
                elif action=='create' and admin and not item:
                    clean(form);result=form.save(commit=False);result.administration=admin;result.save()
                    actor_audit(member,'pa.create',result.pk)
                    return redirect('pa-appointment',organization_id=org.pk,appointment_id=result.pk)
                elif item:
                    latest=get_object_or_404(items.select_for_update(),pk=item.pk)
                    if str(latest.revision)!=data.get('revision'):
                        raise ValueError('L’incarico è cambiato. Ricarica la pagina.')
                    if action=='save':
                        form=AppointmentForm(data,org=org,instance=latest);clean(form)
                        result=form.save(commit=False);result.revision+=1;result.save()
                    elif action=='prepare':
                        if latest.files.filter(revision=latest.revision).exists():
                            raise ValueError('La versione è già preparata.')
                        result=make_file(member,latest)
                    elif action=='event':
                        file=get_object_or_404(latest.files,pk=forms.IntegerField(min_value=1,max_value=2**63-1).clean(data.get('file')))
                        fields=clean(event);day=fields['day']
                        if not date.fromisoformat(file.data['awarded'])<=day<=timezone.localdate():
                            raise ValueError('Data del riscontro incompatibile con il conferimento.')
                        document=fields['evidence'];bytes_from_archive(document,document.size)
                        result=file.events.create(author=member.user,**{k:v for k,v in fields.items() if k!='confirmed'})
                    else:
                        raise ValueError('Operazione non disponibile.')
                else:
                    raise ValueError('Attiva prima lo spazio PA.')
                actor_audit(member,'pa.'+action,result.pk)
            return redirect(request.path)
        except (ValueError,forms.ValidationError,IntegrityError) as exc:
            error='Estremi o riscontro già usati.' if isinstance(exc,IntegrityError) else str(exc)
    communication,publication=status_for(current)
    query=request.GET.get('q','').strip()[:100]
    if query:
        items=items.filter(Q(appointee__icontains=query)|Q(act__icontains=query)|Q(title__icontains=query))
    return render(request,'core/pa_appointments.html',{'org':org,'owner':owner,'admin':admin,'items':items[:100],'item':item,'query':query,
        'configuration':configuration,'form':form,'event':event,'files':files,'current':current,'communication':communication,
        'publication':publication,'holds':bool(item and item.compensation and not (communication and publication)),
        'deadline':shift_month(item.awarded,3) if item else None,'until':shift_month(item.ends,36) if item and item.ends else None,
        'rules':RULES,'source':SOURCE,'portal':PORTAL,'error':error,'action':action},status=400 if error else 200)
