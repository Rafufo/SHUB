from datetime import date
import uuid
from decimal import Decimal
from django.db import transaction
from django.http import HttpResponseForbidden
from django.shortcuts import render,redirect
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods
from .access import membership_for,session_required
from .finance import binding,execute
from .models import ClosingEntry, Organization
from .closing_adjustments import asset_rows, check_owner


@never_cache
@session_required
@require_http_methods(["GET","POST"])
def close_year(request,organization_id):
    member=membership_for(request,organization_id)
    config=binding(organization_id)
    actor=request.user.get_username()[:20]
    source=request.POST if request.method=="POST" else request.GET
    end=source.get("date",str(date.today().year-1)+"-12-31")
    context=dict(org=member.organization,end=end,owner=member.role=="owner",key=str(uuid.uuid4()))
    if request.method=="POST":
        if member.role!="owner":
            return HttpResponseForbidden()
        try:
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=organization_id)
                check_owner(member)
                day = date.fromisoformat(end)
                if ClosingEntry.objects.filter(organization_id=organization_id, status='pending').exists():
                    raise ValueError('Riprendi la registrazione degli assestamenti in attesa prima della chiusura.')
                if day.month == 12 and day.day == 31 and day.year >= 2025:
                    if any(r['quota'] > 0 and not r['entry'] and not r['asset'].retired
                           for r in asset_rows(member.organization, day)):
                        raise ValueError('Registra le quote di ammortamento dei cespiti prima della chiusura.')
                execute(config,dict(action="close_year",actor=actor,date=end,
                    key=source.get("key",""),preview=source.get("preview","")))
        except ValueError as exc:
            context["error"]=str(exc)
        else:
            return redirect(request.path+"?date="+end)
    context["history"]=execute(config,dict(action="closing_history",actor=actor))
    if not any(str(r["datreg"])==end and r["caucon"]=="CHI" for r in context["history"]):
        try:
            preview=execute(config,dict(action="closing_preview",date=end,actor=actor))
            context.update(preview,result=Decimal(preview["result"])/100)
        except ValueError as exc:
            context["error"]=str(exc)
    return render(request,"core/closing.html",context,status=422 if request.method=="POST" and context.get("error") else 200)
