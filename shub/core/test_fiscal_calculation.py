from datetime import date
from decimal import Decimal

from django.test import SimpleTestCase

from .fiscal_calc import calculate_vat, lipe_due
from .sdi import parse_receipt


class FiscalCalculation(SimpleTestCase):
    def sale(self, month, amount, issue=''):
        return dict(day=date(2026,month,5), side='sale', base=Decimal('500'),
                    tax=Decimal(amount), deductible=Decimal('0'), issue=issue)

    def calculate(self, frequency, rows, inputs=None, opening='0'):
        return calculate_vat(2026,frequency,rows,inputs or {},Decimal(opening),date(2027,3,1))[0]

    def test_small_debt_deferral_has_cutoff_and_keeps_the_month_code(self):
        rows = self.calculate('month',[self.sale(1,'100'), self.sale(10,'0.01'), self.sale(11,'10'), self.sale(12,'1')])
        self.assertEqual(rows[0]['deferred'],Decimal('100'))
        self.assertEqual(rows[1]['vp7'],Decimal('100'))
        self.assertEqual((rows[9]['pay'],rows[9]['code']), (Decimal('100.01'),'6010'))
        self.assertEqual((rows[10]['pay'],rows[10]['due']), (Decimal('10'),'2026-12-16'))
        self.assertEqual((rows[11]['pay'],rows[11]['due']), (Decimal('1'),'2027-01-18'))

    def test_quarterly_interest_and_year_end_are_kept_separate(self):
        rows = self.calculate('quarter',[self.sale(3,'10'), self.sale(9,'20'), self.sale(12,'300')])
        self.assertEqual(rows[0]['deferred'],Decimal('10.10'))
        self.assertEqual(rows[2]['pay'],Decimal('30.30'))
        self.assertEqual(rows[2]['due'],'2026-11-16')
        self.assertEqual(rows[3]['vp1'],5)
        self.assertIsNone(rows[3]['vp14_debit'])
        self.assertIsNone(rows[3]['vp12'])
        self.assertFalse(rows[3]['code'])
        self.assertEqual(lipe_due(2026,1),date(2026,6,1))

    def test_credit_caps_and_unclassified_movements_block_the_chain(self):
        rows = self.calculate('month',[self.sale(2,'300',issue='Verifica operazione')],
            {1:{'annual_credit':Decimal('80')},3:{'annual_credit':Decimal('30')}},opening='100')
        self.assertEqual(rows[0]['vp14_credit'],Decimal('80'))
        self.assertTrue(rows[1]['errors'])
        self.assertTrue(rows[2]['errors'])
        self.assertTrue(rows[3]['errors'])

    def test_dtd_cannot_be_used_in_a_receipt(self):
        with self.assertRaisesRegex(ValueError,'non leggibile'):
            parse_receipt(b'<!DOCTYPE RicevutaConsegna [<!ENTITY n "x">]><RicevutaConsegna>&n;</RicevutaConsegna>',
                'IT00000000000_00001.xml',date(2026,1,1),date(2026,1,2))
