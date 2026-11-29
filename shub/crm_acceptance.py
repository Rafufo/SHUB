"""Browser enrolment from the CRM card against an isolated GAzie book."""
from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from django.test import override_settings
from playwright.sync_api import expect, sync_playwright

import operations_acceptance as operations
from core.models import Contact


@override_settings(DEBUG=True)
class CRMAccounting(StaticLiveServerTestCase):
    setUp=operations.OperationsAccounting.setUp
    native=operations.OperationsAccounting.native
    operation=operations.OperationsAccounting.operation
    person=operations.OperationsAccounting.person
    read=operations.OperationsAccounting.read

    def test_member_to_crm_course_and_return(self):
        self.person('Anna Rossi','RSSNNA80A01H501X',self.day.isoformat())
        crm=self.root+'crm/'
        self.assertEqual(self.client.post(crm,{'action':'members'}).status_code,302)
        contact=Contact.objects.get()
        self.native('activity_create',title='Laboratorio museo',starts=str(self.day),capacity=3,mode='free')
        cookie=self.client.cookies['sessionid'].value
        with sync_playwright() as pw, pw.chromium.launch() as browser:
            page=browser.new_page()
            page.context.add_cookies([{'name':'sessionid','value':cookie,'url':self.live_server_url}])
            page.goto(self.live_server_url+crm)
            page.get_by_role('link',name='Anna Rossi').click()
            page.get_by_role('link',name='Iscrivi a un corso').click()
            page.get_by_role('button',name='Iscrivi partecipante').click()
            expect(page.get_by_label('Nome partecipante')).to_have_value('Anna Rossi')
            expect(page.get_by_label('Riferimento partecipante')).to_have_value(contact.booking_reference)
            page.get_by_role('button',name='Conferma iscrizione').click()
            expect(page.get_by_text('Iscrizione confermata',exact=True)).to_be_visible()
            page.goto(self.live_server_url+crm+str(contact.pk)+'/')
            expect(page.get_by_text('Laboratorio museo · Iscrizione confermata',exact=False)).to_be_visible()
        rows=self.read('activities',year=self.day.year)['bookings']
        self.assertEqual(len(rows),1)
        self.assertEqual(rows[0]['person_ref'],contact.booking_reference)
