import csv
import io
import re

from django import forms
from django.core.paginator import Paginator
from django.db import IntegrityError, transaction
from django.db.models import Max, Q
from django.http import Http404, HttpResponse, HttpResponseForbidden, JsonResponse
from django.shortcuts import get_object_or_404, redirect, render
from django.urls import reverse
from django.utils import timezone
from django.utils.text import slugify
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_GET, require_http_methods

from .access import membership_for, session_required
from .agenda import csv_cell
from .annual_projection import fingerprint
from .fiscal import clean
from .heritage_models import HeritageConnection, HeritageCopy, HeritageEdition, HeritageLoan, HeritageRecord, HeritageSite, HeritageTour
from .member_operations import DATE, actor_audit, documents
from .models import Contact, CulturalProject, Membership, Organization
from .sdi import bytes_from_archive

SCHEMAS = {1: {
    'book': {'identifier':'ISBN o identificativo bibliografico','publisher':'Editore e luogo','edition':'Edizione','subject':'Soggetti'},
    'object': {'material':'Materia e tecnica','measurements':'Misure','collection':'Collezione','provenance':'Provenienza'},
    'archive': {'level':'Livello descrittivo','reference':'Segnatura archivistica','extent':'Consistenza','provenance':'Soggetto produttore'},
    'photo': {'technique':'Tecnica fotografica','collection':'Fondo o serie','subject':'Soggetto rappresentato'},
    'tradition': {'community':'Comunità','area':'Area geografica','source':'Fonti e testimonianze'},
    'place': {'address':'Indirizzo','area':'Area geografica','access':'Informazioni per la visita'},
    'media': {'format':'Formato','duration':'Durata','credits':'Crediti'},
}}
LEVELS = [('fonds','Fondo'),('series','Serie'),('file','Fascicolo'),('item','Documento')]
LEVEL_INDEX = {code:i for i,(code,_) in enumerate(LEVELS)}
GALLERY = dict(HeritageRecord.Kind.choices)
CSV_COLUMNS = {'tipo':'kind','inventario':'inventory','titolo':'title','autore':'creator','datazione':'period',
               'descrizione':'description','collocazione':'location','diritti':'rights'}


def editor(member):
    return Membership.objects.filter(pk=member.pk,user__is_active=True,active=True,role__in=('owner','editor')).exists()


class ConnectionForm(forms.ModelForm):
    class Meta:
        model = HeritageConnection
        fields = ('role','contact','project','related')
        labels = {'role':'Relazione (es. autore, sede, finanziatore)','contact':'Persona o ente CRM',
                  'project':'Progetto','related':'Altra scheda (anche luogo o fondo)'}

    def __init__(self,*args,record,**kwargs):
        super().__init__(*args,**kwargs)
        org=record.site.organization_id
        self.fields['contact'].queryset=Contact.objects.filter(organization_id=org).order_by('name')
        self.fields['contact'].label_from_instance=lambda row: row.name
        self.fields['project'].queryset=CulturalProject.objects.filter(organization_id=org).order_by('title')
        self.fields['project'].label_from_instance=lambda row: row.title
        self.fields['related'].queryset=record.site.records.exclude(pk=record.pk).order_by('title')
        self.fields['related'].label_from_instance=lambda row: f'{row.title} · {row.inventory}'

    def clean(self):
        values=super().clean()
        if sum(bool(values.get(field)) for field in ('contact','project','related'))!=1:
            raise forms.ValidationError('Scegli una persona o ente, un progetto oppure una scheda.')
        return values


class SiteForm(forms.ModelForm):
    class Meta:
        model=HeritageSite
        fields=['slug','title','introduction','online']
        labels={'slug':'Indirizzo del portale','title':'Nome del portale','introduction':'Presentazione','online':'Rendi il portale accessibile al pubblico'}
        widgets={'introduction':forms.Textarea(attrs={'rows':4})}

    def clean_slug(self):
        slug=self.cleaned_data['slug'].lower()
        if self.instance.pk and slug!=self.instance.slug:
            raise forms.ValidationError('L’indirizzo resta stabile per i collegamenti alle schede.')
        return slug


class RecordForm(forms.ModelForm):
    class Meta:
        model=HeritageRecord
        fields=['inventory','title','description','creator','period','location','private_notes','parent','master','image','audio',
                'alternative','transcript','rights','rights_until']
        labels={'inventory':'Inventario o identificativo stabile','title':'Titolo','description':'Descrizione pubblicabile','creator':'Autore o responsabilità',
                'period':'Datazione','location':'Collocazione interna','private_notes':'Note riservate','parent':'Unità archivistica superiore',
                'master':'Originale in archivio','image':'Immagine pubblicabile in archivio (JPEG/PNG)','audio':'Audio pubblicabile in archivio (MP3/Ogg/WAV)',
                'alternative':'Testo alternativo dell’immagine','transcript':'Trascrizione o testo dell’audioguida',
                'rights':'Titolarità, licenza o base della pubblicazione','rights_until':'Scadenza del diritto (se prevista)'}
        widgets={'rights_until':DATE,**{name:forms.Textarea(attrs={'rows':4}) for name in ('description','private_notes','transcript')}}

    def __init__(self,*args,site,kind,**kwargs):
        super().__init__(*args,**kwargs)
        self.site,self.kind=site,kind
        for field in ('master','image','audio'):
            self.fields[field].queryset=documents(site.organization_id)
            self.fields[field].label_from_instance=lambda row:f'{row.document.title} · {row.original_name}'
        self.fields['master'].widget.attrs['data-document-profile']='heritage'
        if kind=='archive':
            self.fields['parent'].queryset=site.records.filter(kind='archive').exclude(pk=self.instance.pk).order_by('title')
            self.fields['parent'].label_from_instance=lambda row:f'{row.inventory} · {row.title}'
        else:
            self.fields.pop('parent')
        schema=SCHEMAS[self.instance.schema][kind]
        for key,label in schema.items():
            initial=self.instance.fields.get(key,'')
            if key=='level':
                self.fields['meta_'+key]=forms.ChoiceField(label=label,choices=LEVELS,initial=initial)
            else:
                self.fields['meta_'+key]=forms.CharField(label=label,max_length=260,required=False,initial=initial)

    def clean(self):
        data=super().clean()
        if self.errors:
            return data
        if self.site.records.filter(inventory__iexact=data['inventory']).exclude(pk=self.instance.pk).exists():
            self.add_error('inventory','L’identificativo è già in uso.')
        if self.kind=='archive':
            level=LEVEL_INDEX[data['meta_level']]
            parent=data['parent']
            if (level==0 and parent) or (level>0 and (not parent or LEVEL_INDEX.get(parent.fields.get('level'),-1)>=level)):
                self.add_error('parent','Seleziona un livello superiore coerente con la gerarchia.')
            if self.instance.children.exists() and data['meta_level']!=self.instance.fields.get('level'):
                self.add_error('meta_level','Sposta prima le unità dipendenti.')
        return data


class TourForm(forms.ModelForm):
    stops = forms.CharField(label='Tappe nell’ordine di visita',widget=forms.Textarea(attrs={'rows':5}),max_length=1500,
                            help_text='Indica un codice inventario per riga, fino a 20 schede pubblicate.')

    class Meta:
        model=HeritageTour
        fields=['title','description','stops','online']
        labels={'title':'Titolo del percorso','description':'Descrizione e accessibilità','online':'Rendi visibile il percorso'}
        widgets={'description':forms.Textarea(attrs={'rows':3})}

    def __init__(self,*args,site,**kwargs):
        super().__init__(*args,**kwargs);self.site=site

    def clean_stops(self):
        codes=[s.strip() for s in self.cleaned_data['stops'].splitlines() if s.strip()]
        if not 1<=len(codes)<=20 or len(codes)!=len(set(codes)):
            raise forms.ValidationError('Indica da una a 20 tappe distinte.')
        choices=dict(published_records(self.site).filter(inventory__in=codes).values_list('inventory','id'))
        if len(choices)!=len(codes):
            raise forms.ValidationError('Tutte le tappe devono corrispondere a schede pubblicate di questo portale.')
        return [str(choices[key]) for key in codes]


class CopyForm(forms.ModelForm):
    class Meta:
        model=HeritageCopy
        fields=['number','location','condition']
        labels={'number':'Inventario esemplare','location':'Collocazione','condition':'Condizione'}


def catalog_csv(upload,site):
    if not upload or upload.size>512*1024:
        raise ValueError('Seleziona un CSV fino a 512 KiB.')
    raw=upload.read().decode('utf-8-sig')
    delimiter=';' if ';' in raw.partition('\n')[0] else ','
    reader=csv.DictReader(io.StringIO(raw,newline=''),delimiter=delimiter)
    header=reader.fieldnames or []
    if len(set(header))!=len(header) or not {'tipo','inventario','titolo'}<=set(header) or set(header)-CSV_COLUMNS.keys():
        raise ValueError('Verifica le intestazioni usando il modello CSV del catalogo.')
    known={key.casefold() for key in site.records.values_list('inventory',flat=True)}
    rows=[]
    for count,row in enumerate(reader,2):
        if count>251:
            raise ValueError('Dividi l’importazione in lotti fino a 250 schede.')
        if None in row or None in row.values():
            raise ValueError(f'Numero di colonne incoerente alla riga {count}.')
        values={target:row.get(source,'').strip() for source,target in CSV_COLUMNS.items()}
        if values['kind'] not in GALLERY or not values['title'] or not values['inventory']:
            raise ValueError(f'Controlla tipo, inventario e titolo alla riga {count}.')
        for field,value in values.items():
            limit=HeritageRecord._meta.get_field(field).max_length
            if len(value)>limit:
                raise ValueError(f'Valore troppo lungo alla riga {count}.')
        key=values['inventory'].casefold()
        if key in known:
            raise ValueError(f'Inventario duplicato alla riga {count}.')
        known.add(key)
        values['fields']={'level':'fonds'} if values['kind']=='archive' else {}
        rows.append(values)
    if not rows:
        raise ValueError('Il CSV non contiene schede.')
    return rows


def export_catalog(site,kind,sample):
    response=HttpResponse(content_type='text/csv; charset=utf-8',headers={'Content-Disposition':'attachment; filename="catalogo.csv"'})
    response.write('\ufeff');writer=csv.writer(response,delimiter=';');writer.writerow(CSV_COLUMNS)
    if not sample:
        for values in site.records.filter(kind=kind).order_by('inventory').values_list(*CSV_COLUMNS.values()).iterator():
            writer.writerow(map(csv_cell,values))
    return response


class LoanForm(forms.ModelForm):
    class Meta:
        model=HeritageLoan
        fields=['borrower','reference','started','due']
        labels={'borrower':'Intestatario del prestito','reference':'Riferimento tessera o pratica','started':'Data di uscita','due':'Restituzione prevista'}
        widgets={'started':DATE,'due':DATE}


def media_type(data,kind):
    if kind=='image':
        if data.startswith(b'\xff\xd8\xff'):
            return 'image/jpeg'
        if data.startswith(b'\x89PNG\r\n\x1a\n'):
            return 'image/png'
    else:
        if data.startswith(b'OggS'):
            return 'audio/ogg'
        if data.startswith(b'RIFF') and data[8:12]==b'WAVE':
            return 'audio/wav'
        if data.startswith(b'ID3') or len(data)>=3 and data[0]==255 and data[1]&0xe0==0xe0:
            return 'audio/mpeg'
    raise ValueError('Formato del derivato non riconosciuto.')


def edition_data(record):
    if not record.description.strip() or not record.rights.strip() or record.rights_until and record.rights_until<timezone.localdate():
        raise ValueError('Per la pubblicazione servono descrizione e diritti in corso di validità.')
    if record.image_id and not record.alternative or record.audio_id and not record.transcript:
        raise ValueError('Completa il testo alternativo dell’immagine e la trascrizione dell’audio.')
    if record.kind=='photo' and not record.image_id:
        raise ValueError('Per la fotografia indica il derivato pubblicabile.')
    if record.master_id and record.master_id in (record.image_id,record.audio_id):
        raise ValueError('Seleziona una versione di diffusione distinta dall’originale riservato.')
    media={}
    for name in ('image','audio'):
        item=getattr(record,name)
        if item:
            content=bytes_from_archive(item,item.size)
            media[name]={'mime':media_type(content,name),'hash':item.sha256}
    labels=SCHEMAS[record.schema][record.kind]
    fields={labels[k]:dict(LEVELS).get(v,v) if k=='level' else v for k,v in record.fields.items() if k in labels and v}
    result={k:getattr(record,k) for k in ('title','description','creator','period','inventory','rights','alternative','transcript')}
    return dict(result,kind=record.kind,schema=record.schema,fields=fields,media=media,parent=str(record.parent_id or ''))


def published_records(site):
    return site.records.filter(publication__isnull=False).filter(Q(publication__expires__isnull=True)|Q(publication__expires__gte=timezone.localdate()))


def on_record_change(member,record,action,data,form):
    if data.get('revision')!=str(record.revision):
        raise ValueError('La scheda è cambiata. Ricarica prima di continuare.')
    if action=='save':
        clean(form)
        record=form.save(commit=False)
        record.fields={field:form.cleaned_data['meta_'+field] for field in SCHEMAS[record.schema][record.kind]}
        record.review=None
    elif action=='review':
        if not forms.BooleanField().clean(data.get('confirmed')):
            raise ValueError('Verifica i diritti e i dati pubblicabili.')
        payload=edition_data(record)
        number=(record.editions.aggregate(n=Max('number'))['n'] or 0)+1
        record.review=record.editions.create(number=number,data=payload,digest=fingerprint(payload),image=record.image,
            audio=record.audio,expires=record.rights_until,author=member.user)
    elif action=='publish' and record.review:
        if not forms.BooleanField().clean(data.get('confirmed')) or fingerprint(edition_data(record))!=record.review.digest:
            raise ValueError('Verifica la versione da pubblicare.')
        record.publication=record.review;record.review=None
    elif action=='withdraw' and record.publication:
        record.publication=None
    else:
        raise ValueError('Operazione non disponibile.')
    record.revision+=1;record.save()
    return record


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def heritage(request,organization_id,record_id=None):
    member=membership_for(request,organization_id);org=member.organization
    site=HeritageSite.objects.filter(organization=org).first()
    record=get_object_or_404(site.records.select_related('review','publication','master__document'),pk=record_id) if site and record_id else None
    if record_id and not record:
        raise Http404
    action=request.POST.get('action','');values=request.POST; owner=member.role=='owner'; editable=member.role in ('owner','editor')
    error=''
    kind=record.kind if record else values.get('kind') or request.GET.get('tipo','book')
    if kind not in GALLERY:
        raise Http404
    if site and not record and request.method=='GET' and request.GET.get('csv') in ('model','export'):
        return export_catalog(site,kind,request.GET['csv']=='model')
    preview=request.session.get('heritage_import')
    if preview and (not site or preview['site']!=site.pk):
        preview=None
    site_defaults={'title':org.name,'slug':slugify(org.name)[:90]} if not site else None
    settings=SiteForm(values if action=='site' else None,instance=site,auto_id='site_%s',initial=site_defaults)
    record_form=RecordForm(values if action in ('create','save') else None,site=site,kind=kind,instance=record,auto_id='record_%s') if site else None
    tour=TourForm(values if action=='tour' else None,site=site,auto_id='tour_%s') if site else None
    copy=CopyForm(values if action=='copy' else None,auto_id='copy_%s')
    loan=LoanForm(values if action=='lend' else None)
    connection=ConnectionForm(values if action=='connect' else None,record=record,auto_id='connection_%s') if record else None
    if request.method=='POST':
        owner_actions=('site','publish','withdraw','tour','tour_on','tour_off')
        if not editable or action in owner_actions and not owner:
            return HttpResponseForbidden()
        try:
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                if not editor(member) or action in owner_actions and not Membership.objects.filter(pk=member.pk,role='owner').exists():
                    return HttpResponseForbidden()
                if action=='preview_import' and site and not record:
                    rows=catalog_csv(request.FILES.get('csv'),site)
                    request.session['heritage_import']=dict(site=site.pk,rows=rows,digest=fingerprint(rows),created=timezone.now().timestamp())
                    return redirect(request.path+'?tipo='+kind+'#importa')
                elif action=='import' and site and not record and preview:
                    rows=preview['rows']
                    if values.get('digest')!=preview['digest'] or timezone.now().timestamp()-preview['created']>900:
                        raise ValueError('Anteprima scaduta. Carica di nuovo il CSV.')
                    current={key.casefold() for key in site.records.values_list('inventory',flat=True)}
                    if any(row['inventory'].casefold() in current for row in rows):
                        raise ValueError('Un inventario è già stato usato. Ricontrolla il CSV.')
                    site.records.bulk_create([HeritageRecord(site=site,**values) for values in rows])
                    request.session.pop('heritage_import',None)
                    actor_audit(member,'heritage.import',len(rows))
                    return redirect(request.path+'?tipo='+kind)
                elif action=='site' and not record:
                    clean(settings);row=settings.save(commit=False);row.organization=org;row.save()
                elif action=='create' and site and not record:
                    clean(record_form);row=record_form.save(commit=False);row.site=site;row.kind=kind
                    row.fields={key:record_form.cleaned_data['meta_'+key] for key in SCHEMAS[row.schema][row.kind]}
                    row.save()
                    actor_audit(member,'heritage.create',row.pk)
                    return redirect('heritage-record',organization_id=org.pk,record_id=row.pk)
                elif action in ('tour','tour_on','tour_off') and site and not record:
                    if action=='tour':
                        clean(tour);row=tour.save(commit=False);row.site=site;row.save()
                    else:
                        row=get_object_or_404(site.tours,pk=forms.IntegerField(min_value=1).clean(values.get('target')))
                        if action=='tour_on' and published_records(site).filter(pk__in=row.stops).count()!=len(row.stops):
                            raise ValueError('Pubblica tutte le tappe prima di attivare il percorso.')
                        row.online=action=='tour_on';row.save(update_fields=['online'])
                elif record and action in ('copy','lend','return'):
                    if record.kind!='book':
                        raise ValueError('Gli esemplari e i prestiti appartengono alla Bibliotheca.')
                    if action=='copy':
                        clean(copy);row=copy.save(commit=False);row.record=record;row.site=site;row.save()
                    else:
                        exemplar=get_object_or_404(record.copies,pk=forms.IntegerField(min_value=1).clean(values.get('target')))
                        if action=='lend':
                            fields=clean(loan)
                            if fields['started']>timezone.localdate() or fields['due']<fields['started'] or exemplar.loans.filter(returned__isnull=True).exists():
                                raise ValueError('Esemplare già in prestito o date incoerenti.')
                            row=loan.save(commit=False);row.copy=exemplar;row.save()
                        else:
                            row=exemplar.loans.filter(returned__isnull=True).first()
                            returned=forms.DateField().clean(values.get('returned'))
                            if not row or not row.started<=returned<=timezone.localdate():
                                raise ValueError('Prestito non aperto o data incoerente.')
                            row.returned=returned;row.return_note=forms.CharField(max_length=250,required=False).clean(values.get('note'))
                            row.save(update_fields=['returned','return_note'])
                elif record and action in ('connect','disconnect'):
                    if action=='connect':
                        fields=clean(connection)
                        target={key:fields[key] for key in ('contact','project','related')}
                        row,created=record.connections.get_or_create(**target,defaults={'role':fields['role']})
                        if not created:
                            raise ValueError('Il collegamento è già presente.')
                    else:
                        row=get_object_or_404(record.connections,pk=forms.IntegerField(min_value=1).clean(values.get('target')))
                        actor_audit(member,'heritage.disconnect',row.pk)
                        row.delete()
                        return redirect(request.path)
                elif record:
                    latest=get_object_or_404(site.records.select_for_update(),pk=record.pk)
                    fresh=RecordForm(values,site=site,kind=latest.kind,instance=latest)
                    row=on_record_change(member,latest,action,values,fresh)
                else:
                    raise ValueError('Apri il catalogo o la scheda prima di continuare.')
                actor_audit(member,'heritage.'+action,row.pk)
            return redirect(request.path)
        except (ValueError,forms.ValidationError,IntegrityError,csv.Error) as exc:
            error='Indirizzo o inventario già in uso.' if isinstance(exc,IntegrityError) else str(exc)
    query=request.GET.get('q','').strip()[:100]
    rows=site.records.filter(kind=kind).select_related('publication').order_by('title','pk') if site else HeritageRecord.objects.none()
    if query:
        rows=rows.filter(Q(title__icontains=query)|Q(inventory__icontains=query)|Q(creator__icontains=query))
    copies=[]
    if record and record.kind=='book':
        for exemplar in record.copies.prefetch_related('loans'):
            history=sorted(exemplar.loans.all(),key=lambda row:row.pk,reverse=True)
            bound=values if action=='lend' and values.get('target')==str(exemplar.pk) else None
            loan_form=LoanForm(bound,auto_id=f'loan_{exemplar.pk}_%s',initial={'started':timezone.localdate()})
            copies.append((exemplar,next((entry for entry in history if not entry.returned),None),history,loan_form))
    public_ready=bool(record and site.online and published_records(site).filter(pk=record.pk).exists())
    publications=record.wordpress_publications.filter(profile__organization=org).select_related('edition','profile') if record else []
    return render(request,'core/heritage_staff.html',{'org':org,'site':site,'record':record,'owner':owner,'editable':editable,'kind':kind,'kinds':GALLERY,
        'query':query,'page':Paginator(rows,25).get_page(request.GET.get('pagina')),'settings':settings,'form':record_form,'tour':tour,
        'connection':connection,'connections':record.connections.select_related('contact','project','related') if record else [],
        'public_ready':public_ready,'publications':publications,
        'copy':copy,'copies':copies,'preview':preview,'action':action,'error':error},status=400 if error else 200)


def verified_edition(record):
    edition=record.publication
    if not edition or edition.record_id!=record.pk or fingerprint(edition.data)!=edition.digest:
        raise Http404
    return edition


def media_response(request,edition,kind):
    info=edition.data['media'].get(kind)
    item=getattr(edition,kind)
    if not info or not item or item.document.organization_id!=edition.record.site.organization_id or item.sha256!=info['hash']:
        raise Http404
    try:
        data=bytes_from_archive(item,item.size)
        mime=media_type(data,kind)
        if mime!=info['mime']:
            raise ValueError
    except ValueError as exc:
        raise Http404 from exc
    size=len(data)
    partial=request.headers.get('Range','') if kind=='audio' else ''
    if partial:
        match=re.fullmatch(r'bytes=([0-9]{0,12})-([0-9]{0,12})',partial)
        if not match or not any(match.groups()):
            return HttpResponse(status=416,headers={'Content-Range':f'bytes */{size}'})
        first,last=match.groups()
        start=int(first) if first else max(0,size-int(last))
        end=min(size-1,int(last)) if first and last else size-1
        if start>end:
            return HttpResponse(status=416,headers={'Content-Range':f'bytes */{size}'})
        return HttpResponse(data[start:end+1],status=206,content_type=mime,headers={'Accept-Ranges':'bytes','Content-Range':f'bytes {start}-{end}/{size}'})
    return HttpResponse(data,content_type=mime,headers={'Accept-Ranges':'bytes'} if kind=='audio' else {})


@never_cache
@require_GET
def public_heritage(request,slug,record_id=None,kind=None,tour_id=None):
    site=get_object_or_404(HeritageSite,slug=slug,online=True)
    records=published_records(site).select_related('publication','publication__image__document','publication__audio__document')
    if record_id:
        record=get_object_or_404(records,pk=record_id)
        edition=verified_edition(record)
        if kind in ('image','audio'):
            return media_response(request,edition,kind)
        if kind=='qr':
            import segno

            url=request.build_absolute_uri(reverse('heritage-public-record',kwargs={'slug':site.slug,'record_id':record.pk}))
            output=io.BytesIO()
            segno.make(url,error='m',micro=False).save(output,kind='png',scale=6,border=4)
            return HttpResponse(output.getvalue(),content_type='image/png',headers={'Content-Disposition':'attachment; filename="scheda-qr.png"'})
        if kind:
            raise Http404
        data=edition.data
        related=records.filter(pk=data['parent']).first() if data['parent'] else None
        children=records.filter(publication__data__parent=str(record.pk)).order_by('publication__data__title')
        return render(request,'core/heritage_public.html',{'site':site,'record':record,'data':data,'related':related,'children':children,'kinds':GALLERY})
    if tour_id:
        tour=get_object_or_404(site.tours,pk=tour_id,online=True)
        by_id={str(row.pk):row for row in records.filter(pk__in=tour.stops)}
        if len(by_id)!=len(tour.stops):
            raise Http404
        return render(request,'core/heritage_public.html',{'site':site,'tour':tour,'stops':[by_id[pk] for pk in tour.stops]})
    chosen=request.GET.get('tipo',''); query=request.GET.get('q','').strip()[:100]
    visible_tours=list(site.tours.filter(online=True))
    if visible_tours:
        identifiers={key for route in visible_tours for key in route.stops}
        available={str(key) for key in records.filter(pk__in=identifiers).values_list('pk',flat=True)}
        visible_tours=[route for route in visible_tours if set(route.stops)<=available]
    if chosen in GALLERY:
        records=records.filter(publication__data__kind=chosen)
    if query:
        records=records.filter(Q(publication__data__title__icontains=query)|Q(publication__data__creator__icontains=query)|Q(publication__data__description__icontains=query))
    if request.GET.get('format')=='json':
        rows=[]
        for row in records.order_by('publication__data__title','pk')[:100]:
            data=verified_edition(row).data
            rows.append({'id':str(row.pk),'title':data['title'],'type':data['kind'],'creator':data['creator'],'period':data['period']})
        return JsonResponse({'title':site.title,'items':rows})
    page=Paginator(records.order_by('publication__data__title','pk'),24).get_page(request.GET.get('pagina'))
    return render(request,'core/heritage_public.html',{'site':site,'page':page,'kinds':GALLERY,'chosen':chosen,'query':query,'tours':visible_tours})
