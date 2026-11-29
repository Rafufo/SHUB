import csv
import io
from datetime import date,timedelta
from decimal import Decimal
from unittest.mock import patch
from django.contrib.auth import get_user_model
from django.test import TestCase,Client
from django.utils import timezone
from .models import Organization,Membership,AgendaTask,AgendaFollowup,AgendaEvent
from .agenda_sources import enrich


class AgendaJourney(TestCase):
    def setUp(self):
        self.org=Organization.objects.create(name='Ente agenda')
        self.user=get_user_model().objects.create_user('owner-agenda',password='Test-only-agenda-42')
        self.member=Membership.objects.create(organization=self.org,user=self.user,role='owner')
        self.client.force_login(self.user);self.url=f'/organizations/{self.org.pk}/agenda/'
        self.day=timezone.localdate();self.book={k:[] for k in ('invoice','fee','grant','loan','staff','volunteer')}
        self.invoice=dict(installment=1,id_tes=12,tipdoc='AFA',numfat='F-9',partner='Fornitore',expiry=str(self.day-timedelta(days=1)),amount='200.00',residual='150.00')
        self.book['invoice']=[self.invoice]
        mock=patch('core.agenda.read_book',side_effect=lambda m:self.book);self.reader=mock.start();self.addCleanup(mock.stop)

    def row(self,key):return next(r for r in enrich(self.org.pk,self.book) if r['key']==key)
    def post(self,key,action,**extra):
        row=self.row(key)
        return self.client.post(self.url,dict(key=key,action=action,digest=row['digest'],revision=row['revision'],**extra))
    def task(self):
        response=self.client.post(self.url,dict(action='create',title='Rendiconto convenzione',due=str(self.day),reference='Art. 4 convenzione'))
        self.assertEqual(response.status_code,302,response.content[:200]);return 'manual:'+str(AgendaTask.objects.get().pk)

    def test_automatic_source_read_assignment_and_no_manual_settlement(self):
        self.assertContains(self.client.get(self.url),'150,00')
        self.assertEqual(AgendaFollowup.objects.count(),0) # reads never persist debt replicas
        self.assertEqual(self.post('invoice:1','assign',assignee=self.member.pk,note='Verificare il saldo').status_code,302)
        self.assertEqual(self.post('invoice:1','complete',reason='Pagato').status_code,400)
        self.assertEqual(self.post('invoice:1','edit',title='Nuova',due=str(self.day),reference='Test',reason='Rinvio').status_code,400)
        self.assertEqual(AgendaTask.objects.count(),0);self.assertEqual(AgendaEvent.objects.count(),1)
        self.assertEqual(AgendaFollowup.objects.get().snapshot['amount'],'150.00')

    def test_payment_and_reversal_change_source_keep_assignment(self):
        self.post('invoice:1','assign',assignee=self.member.pk,note='Monitorare')
        self.book['invoice']=[]
        self.assertContains(self.client.get(self.url+'?state=closed'),'Non più aperta alla fonte')
        self.assertEqual(self.client.get(self.url).context['totals']['out'],0)
        self.book['invoice']=[{**self.invoice,'residual':'25.00'}]
        row=self.row('invoice:1');self.assertEqual(row['state'],'open');self.assertEqual(row['amount'],'25.00');self.assertEqual(row['assignee'],self.member.pk)

    def test_native_failure_never_declares_debts_settled_or_exports_partial_data(self):
        self.post('invoice:1','assign',note='Seguire il pagamento');key=self.task()
        self.reader.side_effect=ValueError('offline')
        response=self.client.get(self.url);self.assertContains(response,'Fonte non verificabile');self.assertContains(response,'Totali parziali')
        self.assertEqual(self.client.get(self.url+'?export=csv').status_code,409)
        self.assertEqual(self.client.get(self.url+'?export=ics').status_code,409)
        self.assertEqual(self.post(key,'complete',reason='Consegnato').status_code,302)
        self.assertEqual(self.post('invoice:1','assign',note='Nascondere errore').status_code,400)

    def test_stale_source_or_revision_prevents_overwrite(self):
        row=self.row('invoice:1');self.invoice['residual']='100.00'
        payload=dict(key='invoice:1',action='assign',digest=row['digest'],revision=0,note='Vecchio dato')
        self.assertEqual(self.client.post(self.url,payload).status_code,400)
        self.assertEqual(AgendaFollowup.objects.count(),0)
        row=self.row('invoice:1');self.post('invoice:1','assign',note='Primo operatore')
        payload['digest']=row['digest'];self.assertEqual(self.client.post(self.url,payload).status_code,400)
        self.assertEqual(AgendaFollowup.objects.get().note,'Primo operatore')

    def test_manual_full_journey_and_immutable_history(self):
        key=self.task()
        self.assertEqual(self.post(key,'edit',title='Rendiconto aggiornato',due=str(self.day+timedelta(days=10)),reference='Proroga atto 3',reason='Proroga concessa').status_code,302)
        self.assertEqual(self.post(key,'complete',reason='Ricevuta protocollo 45').status_code,302)
        task=AgendaTask.objects.get();self.assertEqual(task.status,'done');self.assertEqual(task.outcome,'Ricevuta protocollo 45')
        self.assertEqual(self.post(key,'assign',note='Cambiare chiusa').status_code,400)
        self.assertEqual(self.post(key,'reopen',reason='Integrazione richiesta').status_code,302)
        self.assertEqual(self.post(key,'cancel',reason='Atto revocato').status_code,302)
        self.assertEqual(AgendaEvent.objects.count(),5)
        self.assertEqual(AgendaEvent.objects.order_by('pk').first().snapshot['title'],'Rendiconto convenzione')
        self.assertTrue(AgendaEvent.objects.filter(reason='Ricevuta protocollo 45').exists())

    def test_assignee_scope_role_and_revocation(self):
        other=Organization.objects.create(name='Altro');person=get_user_model().objects.create_user('other')
        outsider=Membership.objects.create(organization=other,user=person,role='owner')
        self.assertEqual(self.post('invoice:1','assign',assignee=outsider.pk).status_code,400)
        colleague=Membership.objects.create(organization=self.org,user=person,role='viewer')
        self.assertEqual(self.post('invoice:1','assign',assignee=colleague.pk).status_code,400)
        colleague.role='editor';colleague.save();self.assertEqual(self.post('invoice:1','assign',assignee=colleague.pk).status_code,302)
        colleague.active=False;colleague.save()
        response=self.client.get(self.url+'?assigned=none');self.assertContains(response,'da riassegnare')
        self.assertEqual(self.post('invoice:1','assign',assignee=colleague.pk).status_code,400)

    def test_permissions_csrf_cross_org_and_missing_keys(self):
        key=self.task();self.member.role='editor';self.member.save()
        self.assertEqual(self.post(key,'complete',reason='Fatto').status_code,302)
        self.assertEqual(self.post(key,'reopen',reason='Riapri').status_code,403)
        self.member.role='viewer';self.member.save()
        self.assertEqual(self.client.get(self.url).status_code,200)
        self.assertEqual(self.post('invoice:1','assign',note='Non autorizzato').status_code,403)
        other=Organization.objects.create(name='Altro');self.reader.reset_mock()
        self.assertEqual(self.client.get(f'/organizations/{other.pk}/agenda/').status_code,404);self.reader.assert_not_called()
        secure=Client(enforce_csrf_checks=True);secure.force_login(self.user)
        self.assertEqual(secure.post(self.url,dict(action='create')).status_code,403)
        self.assertEqual(self.client.get(self.url+'?item=invoice:999').status_code,404)
        self.client.logout();self.assertEqual(self.client.get(self.url).status_code,401)

    def test_filters_pagination_and_exports_cover_all_matching_rows(self):
        self.book['invoice']=[{**self.invoice,'installment':i,'id_tes':i,'numfat':str(i)} for i in range(1,62)]
        response=self.client.get(self.url);self.assertEqual(response.context['count'],61);self.assertEqual(len(response.context['page']),50)
        self.assertEqual(response.context['totals']['out'],Decimal('9150'))
        self.assertEqual(len(self.client.get(self.url+'?page=2').context['page']),11)
        export=self.client.get(self.url+'?export=csv')
        self.assertEqual(len(list(csv.reader(io.StringIO(export.content.decode('utf-8-sig')),delimiter=';'))),62)
        self.assertEqual(self.client.get(self.url+'?state=soon').context['count'],0)
        self.assertEqual(self.client.get(self.url+'?direction=in').context['count'],0)
        self.assertEqual(self.client.get(self.url+'?state=overdue').context['count'],61)
        self.assertEqual(self.client.get(self.url+'?since=2027-01-01&until=2026-01-01').status_code,400)
        self.assertEqual(self.client.get(self.url+'?kind=bad').status_code,400)

    def test_csv_formula_ics_newline_unicode_and_private_export(self):
        key=self.task();task=AgendaTask.objects.get();task.title='=HYPERLINK("evil")';task.reference='à'*120+'\r\nBEGIN:VEVENT;';task.save()
        text=self.client.get(self.url+'?kind=manual&export=csv').content.decode('utf-8-sig')
        self.assertIn("'=HYPERLINK",text)
        result=self.client.get(self.url+'?kind=manual&export=ics');text=result.content.decode()
        self.assertEqual(text.count('\r\nBEGIN:VEVENT\r\n'),1)
        self.assertIn('CLASS:PRIVATE',text);self.assertIn('no-store',result['Cache-Control'])
        self.assertTrue(all(len(line.encode())<=75 for line in text.split('\r\n')))
        self.assertIn('\\nBEGIN:VEVENT\\;',text.replace('\r\n ',''))
        self.post(key,'complete',reason='Fatto')
        self.assertNotIn('BEGIN:VEVENT',self.client.get(self.url+'?state=all&kind=manual&export=ics').content.decode())

    def test_invalid_dates_reasons_and_no_empty_completion(self):
        response=self.client.post(self.url,dict(action='create',title='Task',due='2100-01-01',reference='Regola'))
        self.assertEqual(response.status_code,400);self.assertEqual(AgendaTask.objects.count(),0)
        key=self.task();self.assertEqual(self.post(key,'complete',reason='').status_code,400)
        self.assertEqual(self.post(key,'cancel',reason='x'*1001).status_code,400)
        self.assertEqual(self.post(key,'reopen',reason='Già aperta').status_code,400)

    def test_team_deactivation_flags_assignment_and_revokes_agenda_access(self):
        person=get_user_model().objects.create_user('operatore-team',password='Only-test-team-42')
        colleague=Membership.objects.create(organization=self.org,user=person,role='editor')
        self.assertEqual(self.post('invoice:1','assign',assignee=colleague.pk).status_code,302)
        team=f'/organizations/{self.org.pk}/collaboratori/'
        digest=self.client.get(team).context['revision']
        response=self.client.post(team,dict(action='deactivate',membership=colleague.pk,revision=digest,confirmed='on'))
        self.assertEqual(response.status_code,302)
        self.assertContains(self.client.get(self.url+'?assigned=none'),'operatore-team · da riassegnare')
        self.client.force_login(person);self.assertEqual(self.client.get(self.url).status_code,404)

    def test_role_revoked_while_loading_cannot_write_using_old_membership(self):
        def revoke(member):
            Membership.objects.filter(pk=member.pk).update(role='viewer')
            return self.book
        self.reader.side_effect=revoke
        response=self.client.post(self.url,dict(action='create',title='Task',due=str(self.day),reference='Regola'))
        self.assertEqual(response.status_code,403)
        self.assertEqual(AgendaTask.objects.count(),0)
