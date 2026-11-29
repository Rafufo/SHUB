import csv
import io
import json
import subprocess
import tempfile
import uuid
from datetime import date
from decimal import Decimal
from pathlib import Path
from unittest.mock import patch
from django.contrib.auth import get_user_model
from django.core.files.uploadedfile import SimpleUploadedFile
from django.test import TestCase,Client,override_settings
from .models import Organization,Membership,PersonnelBatch,PersonnelLine,PersonnelCommand,PersonnelSource
from .personnel_forms import COLUMNS,parse_csv,BatchForm,LineForm
from .documents import storage


class PersonnelWorkflow(TestCase):
    def setUp(self):
        folder=tempfile.TemporaryDirectory();self.addCleanup(folder.cleanup)
        config=override_settings(PRIVATE_DOCUMENT_ROOT=Path(folder.name));config.enable();self.addCleanup(config.disable)
        self.user=get_user_model().objects.create_user('responsabile-personale')
        self.org=Organization.objects.create(name='ETS personale')
        self.member=Membership.objects.create(organization=self.org,user=self.user,role='owner');self.client.force_login(self.user)
        self.batch=PersonnelBatch.objects.create(organization=self.org,period=date(2026,10,1),reference='Paghe ottobre',created_by=self.user)
        self.root=f'/organizations/{self.org.pk}/personale/';self.url=self.root+str(self.batch.pk)+'/'
        self.row=dict(name='Anna Verdi',tax_code='VRDNNA80A01H501X',kind='employee',area='A',gross='2000.00',employer='600.00',net='1500.00',tax='300.00',social='800.00')
        self.catalog={'batches':[],'dues':[],'costs':[{'codice':300000001,'descri':'Retribuzioni'}],
            'debts':[{'codice':200000001+n,'descri':'Debito '+str(n)} for n in range(3)],'treasury':[{'codice':102000001,'descri':'Banca'}]}
        self.detail={'batch':None,'payments':[]}
        bind=patch('core.personnel.binding',return_value={});bind.start();self.addCleanup(bind.stop)
        self.write_result={'entry':123};self.failure=None
        def engine(cfg,payload):
            if payload['action']=='staff_catalog':return self.catalog
            if payload['action']=='staff_detail':return self.detail
            if self.failure:raise self.failure
            return self.write_result
        self.engine=patch('core.personnel.execute',side_effect=engine).start();self.addCleanup(patch.stopall)

    def post(self,action,**values):
        self.batch.refresh_from_db()
        return self.client.post(self.url,dict(action=action,revision=self.batch.revision,**values))

    def posting(self,**extra):
        data=dict(command=str(uuid.uuid4()),date='2026-11-14',gross_account='300000001',employer_account='300000001',
            net_account='200000001',tax_account='200000002',social_account='200000003',net_due='2026-11-10',tax_due='2026-11-16',social_due='2026-11-16',confirmed='on')
        data.update(extra);return self.post('post',**data)

    def csv(self,rows=None):
        out=io.StringIO(newline='');writer=csv.DictWriter(out,fieldnames=COLUMNS,delimiter=';');writer.writeheader();writer.writerows(rows if rows is not None else [self.row])
        return SimpleUploadedFile('paghe.csv',out.getvalue().encode('utf-8-sig'),content_type='text/csv')

    def test_pages_and_template(self):
        for url in [self.root,self.url,self.url+'?export=report']:
            response=self.client.get(url);self.assertEqual(response.status_code,200);self.assertIn('no-store',response['Cache-Control'])
        self.assertContains(self.client.get(self.url+'?export=template'),';'.join(COLUMNS))

    def test_manual_post_snapshot_and_immutable_rows(self):
        self.assertEqual(self.post('line',**self.row).status_code,302)
        self.assertEqual(self.posting().status_code,302)
        self.batch.refresh_from_db();self.assertEqual(self.batch.status,'posted')
        command=PersonnelCommand.objects.get();self.assertEqual(command.status,'done');self.assertEqual(command.payload['lines'][0]['gross'],'2000.00')
        self.assertEqual(self.post('remove',line=self.batch.lines.get().pk).status_code,400)
        self.assertEqual(self.posting().status_code,400)

    def test_csv_preview_original_and_duplicate_prevention(self):
        self.assertEqual(self.post('import',file=self.csv()).status_code,302)
        self.assertEqual(self.batch.status,'draft');self.assertEqual(self.batch.lines.count(),1);self.assertEqual(PersonnelCommand.objects.count(),0)
        source=PersonnelSource.objects.get();self.assertTrue(storage().exists(source.document.storage_key))
        self.assertEqual(self.post('import',file=self.csv()).status_code,400);self.assertEqual(self.batch.lines.count(),1)
        self.assertEqual(self.posting().status_code,302)
        self.assertEqual(PersonnelCommand.objects.get().payload['sources'][0]['sha256'],source.document.sha256)

    def test_invalid_csv_is_atomic(self):
        second={**self.row,'tax_code':'RSSMRA80A01H501X','net':'10'}
        self.assertEqual(self.post('import',file=self.csv([self.row,second])).status_code,400)
        self.assertEqual(self.batch.lines.count(),0);self.assertEqual(PersonnelSource.objects.count(),0)
        self.assertEqual(self.post('import',file=self.csv([self.row,self.row])).status_code,400)
        self.assertEqual(self.batch.lines.count(),0)

    def test_validation_balances_dates_negative_and_zero(self):
        for overrides in ({'net':'1501'},{'tax':'-1'},{'gross':'0'},{'tax_code':'INVALID'},{'kind':'invoice'}):
            self.assertEqual(self.post('line',**{**self.row,**overrides}).status_code,400)
        self.assertFalse(BatchForm({'period':'0000-01','reference':'test'}).is_valid())
        self.assertEqual(self.posting().status_code,400)
        self.post('line',**self.row)
        self.assertEqual(self.posting(date='2099-01-01').status_code,400)
        self.assertEqual(self.posting(tax_account='200000001').status_code,400)

    def test_roles_and_tenant_isolation(self):
        self.member.role='editor';self.member.save()
        self.assertEqual(self.post('line',**self.row).status_code,302);self.assertEqual(self.posting().status_code,403)
        self.member.role='viewer';self.member.save()
        self.assertEqual(self.client.get(self.url).status_code,200);self.assertEqual(self.post('line',**self.row).status_code,403)
        other=Organization.objects.create(name='Altro ente')
        self.assertEqual(self.client.get(f'/organizations/{other.pk}/personale/{self.batch.pk}/').status_code,404)
        self.member.active=False;self.member.save();self.assertEqual(self.client.get(self.url).status_code,404)

    def test_stale_revision_and_duplicate_reference(self):
        self.post('line',**self.row)
        response=self.client.post(self.url,{'action':'remove','revision':'0','line':self.batch.lines.get().pk})
        self.assertEqual(response.status_code,400);self.assertEqual(self.batch.lines.count(),1)
        self.assertEqual(self.client.post(self.root,dict(action='create',period='2026-10',reference='Paghe ottobre')).status_code,400)

    def test_timeout_reuses_frozen_command(self):
        self.post('line',**self.row);self.failure=subprocess.TimeoutExpired('php',30)
        self.assertEqual(self.posting().status_code,400)
        command=PersonnelCommand.objects.get();self.assertEqual(command.status,'pending');payload=command.payload
        self.assertEqual(self.post('line',**{**self.row,'tax_code':'RSSMRA80A01H501X'}).status_code,400)
        self.failure=None
        self.assertEqual(self.post('resume',command=str(command.pk)).status_code,302)
        self.assertEqual(self.engine.call_args.args[1],payload)
        self.batch.refresh_from_db();self.assertEqual(self.batch.status,'posted')

    def test_native_rejection_restores_draft_and_can_retry(self):
        self.post('line',**self.row);self.failure=ValueError('Periodo chiuso')
        self.assertEqual(self.posting().status_code,400);self.batch.refresh_from_db();self.assertEqual(self.batch.status,'draft')
        self.assertEqual(PersonnelCommand.objects.get().status,'failed');self.failure=None
        self.assertEqual(self.posting().status_code,302)

    def test_original_integrity_checked_before_posting(self):
        self.post('import',file=self.csv());source=PersonnelSource.objects.get();storage().delete(source.document.storage_key)
        self.assertEqual(self.posting().status_code,400);self.assertEqual(PersonnelCommand.objects.count(),0)

    def test_payments_and_bulk_send_native_expected_balances(self):
        self.post('line',**self.row);self.posting()
        self.catalog['dues']=[dict(id=1,batch=str(self.batch.pk),name='Anna',kind='net',due='2026-11-10',amount='1500',remaining='1000'),
                              dict(id=2,batch=str(self.batch.pk),name='Anna',kind='tax',due='2026-11-16',amount='300',remaining='300')]
        fields=dict(command=str(uuid.uuid4()),date='2026-11-14',treasury='102000001',reference='Quietanza 1',confirmed='on')
        self.assertEqual(self.post('pay',due='1',amount='500',**fields).status_code,302)
        command=PersonnelCommand.objects.get(pk=fields['command']);self.assertEqual(command.payload['payments'],[{'due':1,'amount':'500','expected':'1000'}])
        fields['command']=str(uuid.uuid4())
        self.assertEqual(self.post('bulk',kind='tax',**fields).status_code,302)
        self.assertEqual(PersonnelCommand.objects.get(pk=fields['command']).payload['payments'],[{'due':2,'amount':'300','expected':'300'}])

    def test_csrf_and_unknown_action(self):
        client=Client(enforce_csrf_checks=True);client.force_login(self.user)
        self.assertEqual(client.post(self.url,{'action':'line',**self.row}).status_code,403)
        self.assertEqual(self.post('nonsense').status_code,400)
        self.assertEqual(self.post('resume',command='not-a-uuid').status_code,400)
