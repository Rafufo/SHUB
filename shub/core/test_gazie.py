from unittest.mock import MagicMock
from decimal import Decimal
from django.test import SimpleTestCase
from .gazie import prefix, inspect_company


class GazieInspectionTests(SimpleTestCase):
    def test_table_names_cannot_be_injected(self):
        for invalid in [0, -1, 1000, '1; DROP TABLE', True, 1.0]:
            with self.assertRaises(ValueError):
                prefix(invalid)
        self.assertEqual(prefix(4), 'gaz_004')

    def test_empty_company_is_not_reported_as_validated_flow(self):
        conn = MagicMock()
        cursor = conn.cursor.return_value.__enter__.return_value
        cursor.fetchall.side_effect = [
            [{'name': name, 'engine': 'MyISAM'} for name in ['tesdoc','tesmov','rigmoc','rigmoi','paymov']],
            [], [], [], [], []]
        cursor.fetchone.side_effect = [{'n': 0}, {'n': 0}]
        report = inspect_company(conn, 1)
        self.assertFalse(report['has_data_for_flow_validation'])
        self.assertFalse(report['transactional_tables'])
        for call in cursor.execute.call_args_list:
            self.assertTrue(call.args[0].startswith('SELECT '))

    def test_missing_tables_stop_inspection(self):
        conn = MagicMock()
        conn.cursor.return_value.__enter__.return_value.fetchall.return_value = []
        with self.assertRaises(ValueError):
            inspect_company(conn, 1)
