import csv
import uuid
from datetime import date
from subprocess import TimeoutExpired

from django import forms
from django.core.exceptions import ValidationError
from django.db import IntegrityError, transaction
from django.db.models import Q, Sum
from django.http import Http404, HttpResponse, HttpResponseForbidden
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import membership_for, session_required
from .agenda import csv_cell
from .closing_adjustments import check_owner
from .finance import binding, execute
from .fiscal import clean
from .member_operations import DATE, DATETIME, actor_audit, documents
from .models import EmploymentAgreement, EmploymentPresence, NatureGift, Organization, Volunteer, VolunteerShift
from .sdi import bytes_from_archive


class ShiftForm(forms.ModelForm):
    class Meta:
        model = VolunteerShift
        fields = ['volunteer','activity','place','starts','ends']
        labels = {'volunteer':'Volontario','activity':'Attività','place':'Luogo','starts':'Inizio','ends':'Fine'}
        widgets = {'starts':DATETIME,'ends':DATETIME}

    def __init__(self, *args, org, **kwargs):
        super().__init__(*args, **kwargs)
        self.fields['volunteer'].queryset = Volunteer.objects.filter(organization=org).order_by('name')
        self.fields['volunteer'].label_from_instance = lambda v: v.name


class ShiftOutcome(forms.Form):
    outcome = forms.ChoiceField(label='Esito',choices=[('done','Presente'),('absent','Assente'),('cancelled','Annullato')])
    attended_from = forms.DateTimeField(label='Ora di ingresso',widget=DATETIME,required=False)
    attended_until = forms.DateTimeField(label='Ora di uscita',widget=DATETIME,required=False)
    break_minutes = forms.IntegerField(label='Pausa (minuti)',min_value=0,max_value=720,required=False)
    note = forms.CharField(label='Nota o motivo dell’assenza',max_length=250,required=False)


def span_minutes(start,end):
    return int((end.timestamp()-start.timestamp())//60)


def check_shift(volunteer,start,end,exclude=None):
    duration = span_minutes(start,end)
    if not 0 < duration <= 24*60:
        raise ValueError('Indica un intervallo positivo entro 24 ore.')
    first, last = timezone.localtime(start).date(),timezone.localtime(end).date()
    if first < volunteer.started or (volunteer.ended and last > volunteer.ended):
        raise ValueError('Il turno deve rientrare nel periodo del volontario.')
    if not volunteer.insurance.filter(starts__lte=first,ends__gte=last).exists():
        raise ValueError('Per il periodo indicato serve l’assicurazione del volontario.')
    overlaps = volunteer.shifts.exclude(pk=exclude).exclude(outcome__in=('cancelled','absent'))
    if overlaps.filter(Q(outcome='planned',starts__lt=end,ends__gt=start)|Q(outcome='done',attended_from__lt=end,attended_until__gt=start)).exists():
        raise ValueError('Il volontario ha già un turno sovrapposto.')
    return duration


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def shifts(request,organization_id):
    member=membership_for(request,organization_id); org=member.organization
    owner=member.role=='owner'
    if request.method=='POST' and not owner:
        return HttpResponseForbidden()
    data=request.POST; action=data.get('action','')
    rows=VolunteerShift.objects.filter(volunteer__organization=org).select_related('volunteer').order_by('-starts','-pk')
    identifier=data.get('target') or request.GET.get('turno')
    selected=None
    if identifier:
        try:
            identifier=forms.IntegerField(min_value=1,max_value=2**63-1).clean(identifier)
        except ValidationError as exc:
            raise Http404 from exc
        selected=get_object_or_404(rows,pk=identifier)
    form=ShiftForm(data if action=='create' else None,org=org)
    result=ShiftOutcome(data if action=='outcome' else None)
    error=''
    if action:
        try:
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk); check_owner(member)
                if action=='create':
                    values=clean(form)
                    check_shift(values['volunteer'],values['starts'],values['ends'])
                    shift=form.save()
                elif action=='outcome' and selected:
                    shift=get_object_or_404(rows.select_for_update(),pk=selected.pk)
                    if shift.outcome!='planned':
                        raise ValueError('L’esito è già registrato.')
                    values=clean(result)
                    start,end=values['attended_from'],values['attended_until']
                    pause=values['break_minutes'] or 0
                    if values['outcome']=='done':
                        if not start or not end or end>timezone.now() or timezone.localtime(start).date()!=timezone.localtime(shift.starts).date():
                            raise ValueError('Indica le ore effettive del turno, entro oggi.')
                        if pause >= check_shift(shift.volunteer,start,end,exclude=shift.pk):
                            raise ValueError('La pausa deve essere inferiore alla durata del turno.')
                    elif start or end or pause or not values['note'] or (values['outcome']=='absent' and shift.starts>timezone.now()):
                        raise ValueError('Indica il motivo e verifica l’orario del turno.')
                    shift.outcome,shift.attended_from,shift.attended_until,shift.break_minutes,shift.note=(values['outcome'],start,end,pause,values['note'])
                    shift.save(update_fields=['outcome','attended_from','attended_until','break_minutes','note'])
                else:
                    raise ValueError('Operazione non disponibile.')
                actor_audit(member,'shift.'+action,shift.pk)
            return redirect(request.path)
        except (ValueError,IntegrityError,ValidationError) as exc:
            error=str(exc)
    visible=list(rows[:150])
    for row in visible:
        row.actual = span_minutes(row.attended_from,row.attended_until)-row.break_minutes if row.outcome=='done' else None
    return render(request,'core/volunteer_shifts.html',{'org':org,'owner':owner,'form':form,'result':result,'selected':selected,
        'rows':visible,'error':error},status=400 if error else 200)


class AgreementForm(forms.ModelForm):
    tax_code = forms.RegexField(r'^[a-zA-Z0-9]{16}$',label='Codice fiscale')

    class Meta:
        model = EmploymentAgreement
        fields = ['name','tax_code','kind','reference','starts','ends','terms','document']
        labels = {'name':'Nominativo','kind':'Rapporto','reference':'Estremi del contratto','starts':'Decorrenza','ends':'Scadenza',
                  'terms':'Qualifica, orario e condizioni applicate','document':'Contratto sottoscritto in archivio'}
        widgets = {'starts':DATE,'ends':DATE}

    def __init__(self,*args,org,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['document'].queryset=documents(org)
        self.fields['document'].label_from_instance=lambda v:f'{v.document.title} · {v.original_name}'

    def clean_tax_code(self):
        return self.cleaned_data['tax_code'].upper()


class AttendanceForm(forms.ModelForm):
    class Meta:
        model=EmploymentPresence
        fields=['day','minutes','kind','note']
        labels={'day':'Giorno','minutes':'Minuti','kind':'Voce','note':'Motivo o riferimento'}
        widgets={'day':DATE}


def month_requested(request):
    raw=request.GET.get('mese',timezone.localdate().strftime('%Y-%m'))
    if len(raw)!=7 or not raw.isascii():
        raise Http404
    try:
        return date.fromisoformat(raw+'-01')
    except ValueError as exc:
        raise Http404 from exc


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def employment(request,organization_id,agreement_id=None):
    member=membership_for(request,organization_id);org=member.organization;owner=member.role=='owner'
    if request.method=='POST' and not owner:
        return HttpResponseForbidden()
    registry=EmploymentAgreement.objects.filter(organization=org).select_related('document__document').order_by('name','-starts')
    selected=get_object_or_404(registry,pk=agreement_id) if agreement_id else None
    month=month_requested(request);data=request.POST;action=data.get('action','');error=''
    agreement=AgreementForm(data if action=='agreement' else None,org=org)
    attendance=AttendanceForm(data if action in ('attendance','correct') else None,initial={'day':timezone.localdate()})
    if action:
        try:
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk);check_owner(member)
                if action=='agreement' and not selected:
                    values=clean(agreement)
                    start,end=values['starts'],values['ends']
                    previous=registry.filter(tax_code=values['tax_code']).filter(Q(ends__isnull=True)|Q(ends__gte=start))
                    if end and (end<start or previous.filter(starts__lte=end).exists()) or not end and previous.exists():
                        raise ValueError('Date incoerenti o altro contratto sovrapposto per la stessa persona.')
                    bytes_from_archive(values['document'],values['document'].size)
                    row=agreement.save(commit=False);row.organization=org;row.save()
                    actor_audit(member,'employment.agreement',row.pk)
                    return redirect('operations-agreement',organization_id=org.pk,agreement_id=row.pk)
                if not selected:
                    raise ValueError('Apri prima un rapporto.')
                if action=='end':
                    end=forms.DateField().clean(data.get('end'))
                    selected=get_object_or_404(registry,pk=agreement_id)
                    if selected.ends or end<selected.starts or selected.presences.filter(day__gt=end,cancelled=False).exists():
                        raise ValueError('Verifica scadenza e presenze già registrate.')
                    selected.ends=end;selected.save(update_fields=['ends'])
                    row=selected
                elif action in ('attendance','correct','cancel'):
                    previous=None
                    if action!='attendance':
                        target=forms.IntegerField(min_value=1).clean(data.get('target'))
                        previous=get_object_or_404(selected.presences,cancelled=False,pk=target)
                        previous.cancelled=True;previous.save(update_fields=['cancelled'])
                    if action=='cancel':
                        if not data.get('reason','').strip() or len(data['reason'])>250:
                            raise ValueError('Indica il motivo dello storno.')
                        actor_audit(member,'employment.cancel_reason',data['reason'][:100])
                        row=previous
                    else:
                        values=clean(attendance);day=values['day']
                        if day>timezone.localdate() or day<selected.starts or (selected.ends and day>selected.ends) or not 0<values['minutes']<=1440:
                            raise ValueError('Data fuori dal rapporto o durata non valida.')
                        if action=='correct' and (previous.day!=day or not values['note']):
                            raise ValueError('Indica il motivo e mantieni la data della presenza da rettificare.')
                        row=attendance.save(commit=False);row.agreement=selected;row.replaced=previous;row.save()
                else:
                    raise ValueError('Operazione non disponibile.')
                actor_audit(member,'employment.'+action,row.pk)
            return redirect(request.path+f'?mese={month:%Y-%m}')
        except (ValidationError,ValueError,IntegrityError) as exc:
            error='Una presenza attiva esiste già per il giorno.' if isinstance(exc,IntegrityError) else str(exc)
    presences=EmploymentPresence.objects.filter(agreement__organization=org,day__year=month.year,day__month=month.month).select_related('agreement').order_by('day','pk')
    if selected:
        presences=presences.filter(agreement=selected)
    if request.method=='GET' and request.GET.get('export')=='csv':
        response=HttpResponse(content_type='text/csv; charset=utf-8',headers={'Content-Disposition':f'attachment; filename="presenze-{month:%Y-%m}.csv"'})
        response.write('\ufeff'); writer=csv.writer(response,delimiter=';')
        writer.writerow(['Codice fiscale','Persona','Contratto','Data','Voce','Minuti','Nota'])
        for p in presences.filter(cancelled=False):
            writer.writerow(map(csv_cell,[p.agreement.tax_code,p.agreement.name,p.agreement.reference,p.day,p.get_kind_display(),p.minutes,p.note]))
        return response
    totals=presences.filter(cancelled=False).order_by().values('kind').annotate(minutes=Sum('minutes'))
    labels=dict(EmploymentPresence._meta.get_field('kind').choices)
    correction=request.GET.get('rettifica')
    row=presences.filter(pk=correction,cancelled=False).first() if correction and len(correction)<19 and correction.isascii() and correction.isdigit() else None
    if row and not attendance.is_bound:
        attendance=AttendanceForm(instance=row,initial={'note':''})
    return render(request,'core/employment.html',{'org':org,'owner':owner,'registry':registry,'selected':selected,'form':agreement,'presence':attendance,
        'rows':presences,'month':month,'correction':row,'totals':[(labels[r['kind']],r['minutes']) for r in totals],'error':error},status=400 if error else 200)


class NatureForm(forms.ModelForm):
    tax_code = forms.RegexField(r'^(?:[0-9]{11}|[a-zA-Z0-9]{16})$',label='Codice fiscale del donatore')
    confirmed = forms.BooleanField(label='Confermo utilizzo statutario, documenti del donatore e criterio di valutazione.')

    class Meta:
        model=NatureGift
        fields=['donor','tax_code','goods','destination','received','value','criteria','basis','donor_document','appraisal','appraised','journal']
        labels={'donor':'Donatore','goods':'Beni, quantità e descrizione','destination':'Destinazione statutaria dichiarata','received':'Data del trasferimento',
                'value':'Valore complessivo (€)','criteria':'Criterio di valutazione','basis':'Base documentata della stima o criterio d’impresa',
                'donor_document':'Dichiarazione del donatore in archivio','appraisal':'Copia perizia giurata','appraised':'Data della perizia',
                'journal':'Scrittura di competenza (facoltativa)'}
        widgets={'received':DATE,'appraised':DATE,'goods':forms.Textarea(attrs={'rows':3})}

    def __init__(self,*args,org,**kwargs):
        super().__init__(*args,**kwargs)
        for field in ('donor_document','appraisal'):
            self.fields[field].queryset=documents(org)
            self.fields[field].label_from_instance=lambda v:f'{v.document.title} · {v.original_name}'

    def clean(self):
        data=super().clean()
        if self.errors:
            return data
        value,day=data['value'],data['received']
        if value<=0 or day>timezone.localdate():
            raise ValidationError('Indica il valore positivo e la data effettiva del trasferimento.')
        if data['criteria']=='normal' and value>30000:
            raise ValidationError('Per il valore normale sopra € 30.000 serve una perizia giurata.')
        if data['criteria']=='appraisal':
            estimate=data['appraised']
            if not estimate or not data['appraisal'] or not 0 <= (day-estimate).days <= 90:
                raise ValidationError('Associa la perizia giurata datata entro i 90 giorni precedenti il trasferimento.')
        elif data['appraised'] or data['appraisal']:
            raise ValidationError('Per una perizia indica il criterio corrispondente.')
        data['tax_code']=data['tax_code'].upper()
        return data


def verify_gift_entry(member,entry,day,amount):
    if entry:
        execute(binding(member.organization_id),{'action':'nature_entry','actor':member.user.get_username()[:20],
            'id':entry,'date':str(day),'amount':str(amount)})


def nature_book(member):
    return execute(binding(member.organization_id),{'action':'nature_catalog','actor':member.user.get_username()[:20]})


def post_nature(member,row,action,data):
    config=binding(member.organization_id)
    book=nature_book(member)
    existing=next((r for r in book['postings'] if r['gift']==str(row.native_key)),None)
    if action=='post' and not row.journal:
        if existing:
            entry=existing['entry']
        else:
            debit=forms.IntegerField(min_value=1).clean(data.get('debit'))
            credit=forms.IntegerField(min_value=1).clean(data.get('credit'))
            entry=execute(config,{'action':'nature_post','actor':member.user.get_username()[:20],
                'key':str(uuid.uuid5(row.native_key,'post')),'gift':str(row.native_key),'number':row.pk,
                'date':str(row.received),'amount':str(row.value),'debit':debit,'credit':credit})['entry']
        row.journal=entry;row.save(update_fields=['journal'])
    elif action=='reverse' and existing and row.journal==existing['entry']:
        day=forms.DateField().clean(data.get('reversed'))
        reason=forms.CharField(max_length=65).clean(data.get('reason'))
        if not existing['reversal']:
            execute(config,{'action':'nature_reverse','actor':member.user.get_username()[:20],
                'key':str(uuid.uuid5(row.native_key,'reverse')),'gift':str(row.native_key),'date':str(day),'reason':reason})
        row.cancelled=True;row.save(update_fields=['cancelled'])
    else:
        raise ValueError('La scrittura è già associata o richiede una rettifica nel registro originario.')


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def nature(request,organization_id):
    member=membership_for(request,organization_id);org=member.organization;owner=member.role=='owner'
    if request.method=='POST' and not owner:
        return HttpResponseForbidden()
    registry=NatureGift.objects.filter(organization=org).select_related('donor_document','appraisal').order_by('-received','-pk')
    target=request.GET.get('ricevuta')
    if request.method=='GET' and target:
        if not target.isascii() or not target.isdigit() or len(target)>18:
            raise Http404
        gift=get_object_or_404(registry,pk=target,cancelled=False)
        return render(request,'core/nature_receipt.html',{'org':org,'gift':gift})
    action=request.POST.get('action','');error='';form=NatureForm(request.POST if action=='register' else None,org=org)
    if action:
        try:
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk);check_owner(member)
                if action=='register':
                    values=clean(form)
                    for doc in (values['donor_document'],values['appraisal']):
                        if doc:
                            bytes_from_archive(doc,doc.size)
                    if registry.filter(donor_document=values['donor_document'],cancelled=False).exists():
                        raise ValueError('La dichiarazione è già associata a un’erogazione attiva.')
                    verify_gift_entry(member,values['journal'],values['received'],values['value'])
                    row=form.save(commit=False);row.organization=org;row.save()
                else:
                    row=get_object_or_404(registry,pk=forms.IntegerField(min_value=1).clean(request.POST.get('target')),cancelled=False)
                    if action=='link' and not row.journal:
                        entry=forms.IntegerField(min_value=1).clean(request.POST.get('journal'))
                        verify_gift_entry(member,entry,row.received,row.value)
                        row.journal=entry;row.save(update_fields=['journal'])
                    elif action in ('post','reverse'):
                        post_nature(member,row,action,request.POST)
                    elif action=='cancel' and not row.journal:
                        if any(r['gift']==str(row.native_key) for r in nature_book(member)['postings']):
                            raise ValueError('Esiste già una scrittura contabile. Recuperala prima di annullare.')
                        reason=forms.CharField(max_length=95).clean(request.POST.get('reason'))
                        row.cancelled=True;row.save(update_fields=['cancelled']);actor_audit(member,'nature.reason',reason)
                    else:
                        raise ValueError('Per una donazione già collegata occorre verificare l’eventuale storno in contabilità.')
                actor_audit(member,'nature.'+action,row.pk)
            return redirect(request.path)
        except Http404 as exc:
            if action in ('post','reverse','register','cancel','link') and not str(exc):
                error='Collegamento ai registri contabili non disponibile per questo ente.'
            else:
                raise
        except (ValueError,ValidationError,IntegrityError,TimeoutExpired,OSError) as exc:
            error='Scrittura contabile già associata.' if isinstance(exc,IntegrityError) else str(exc)
    try:
        book=nature_book(member)
    except (Http404,ValueError,OSError,TimeoutExpired):
        book={'accounts':[],'postings':[]}
    posted={entry['gift']:entry for entry in book['postings']}
    for row in registry:
        row.posted=posted.get(str(row.native_key))
    return render(request,'core/nature_gifts.html',{'org':org,'owner':owner,'registry':registry,'form':form,'error':error,
        'debit_accounts':[a for a in book['accounts'] if int(a['codice'])//100000000 in (1,3)],
        'credit_accounts':[a for a in book['accounts'] if int(a['codice'])//100000000==4]},status=400 if error else 200)
