from decimal import Decimal
from django.test import SimpleTestCase
from .cash_report import pending_source, source_classification


class InvoiceClassificationTests(SimpleTestCase):
    def test_accounts_must_all_be_mapped_to_the_same_area(self):
        row = {"accounts": "[4001,4001,4002]", "invoice": 8}
        rules = {("account", 4001): "A"}
        self.assertEqual(source_classification(row, rules), (None, None))
        rules["account", 4002] = "B"
        self.assertEqual(source_classification(row, rules), (None, None))
        self.assertEqual(pending_source(row), ("invoice", 8))
        rules["account", 4002] = "A"
        self.assertEqual(source_classification(row, rules)[0], "A")
        self.assertEqual(pending_source({"accounts": "[4001,4001]"}), ("account", 4001))

    def test_document_overrides_course_and_accounts(self):
        row = {"invoice": 8, "activity": 8, "accounts": "[8]"}
        rules = {("activity", 8): "A", ("account", 8): "B", ("gift", 8): "E"}
        self.assertEqual(source_classification(row, rules)[0], "A")
        self.assertEqual(source_classification(row, {**rules, ("invoice", 8): "C"})[0], "C")
        self.assertEqual(source_classification({"award": 8}, rules), (None, None))


class InvoiceRoundingTests(SimpleTestCase):
    def test_successive_cents_preserve_each_area_even_across_years(self):
        from .invoice_allocation import cumulative_shares
        weights = {"A":15,"B":15,"C":9,"D":5,"E":5,"T":2}
        previous = cumulative_shares(weights,0)
        for cents in range(1,sum(weights.values())+1):
            current = cumulative_shares(weights,cents)
            differences = [current[key]-previous[key] for key in weights]
            self.assertEqual(sum(differences),1)
            self.assertGreaterEqual(min(differences),0)
            previous = current
        self.assertEqual(previous,weights)

    def test_vat_reconciliation_and_credit(self):
        from .invoice_allocation import invoice_allocation, invoice_gross_lines
        detail = {"lines":[{"id":i,"vat":vat,"account":8,"type":0,"net":n}
                           for i,vat,n in [(2,1,3),(3,1,3),(4,2,100)]],
                  "tax":[{"vat":1,"base":6,"tax":1},{"vat":2,"base":100,"tax":10}]}
        gross = invoice_gross_lines(detail)
        self.assertEqual(gross,{2:4,3:3,4:110})
        rules = {("account",8):"A",("line",4):"C"}
        row = {"flow":"0.17","previous_paid":"1.00","adjusted":0,"due_total":"1.17"}
        self.assertEqual(sum(invoice_allocation(row,detail,rules,gross).values()),Decimal("0.17"))
        self.assertFalse(invoice_allocation({**row,"adjusted":1},detail,rules,gross))
        self.assertFalse(invoice_allocation({**row,"due_total":"1.18"},detail,rules,gross))
        self.assertFalse(invoice_gross_lines({**detail,"tax":[]}))

