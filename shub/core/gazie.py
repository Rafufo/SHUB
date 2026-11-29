"""Read-only accounting diagnostics. Never posts or recomputes fiscal documents."""
import os
import pymysql


def prefix(company_id):
    if type(company_id) is not int or not 1 <= company_id <= 999:
        raise ValueError('Azienda GAzie non valida: atteso intero tra 1 e 999.')
    return f'gaz_{company_id:03d}'


def connect():
    return pymysql.connect(host=os.environ.get('SHUB_GAZIE_HOST', '127.0.0.1'),
        port=int(os.environ.get('SHUB_GAZIE_PORT', '3306')),
        user=os.environ['SHUB_GAZIE_USER'], password=os.environ.get('SHUB_GAZIE_PASSWORD', ''),
        database=os.environ.get('SHUB_GAZIE_DATABASE', 'gazie'),
        charset='utf8mb4', cursorclass=pymysql.cursors.DictCursor,
        connect_timeout=5, read_timeout=15, write_timeout=15, autocommit=True)


def inspect_company(connection, company_id):
    p = prefix(company_id)
    with connection.cursor() as cursor:
        cursor.execute('SELECT TABLE_NAME AS name, ENGINE AS engine FROM information_schema.TABLES '
                       'WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (%s,%s,%s,%s,%s)',
                       tuple(p+t for t in ('tesdoc', 'tesmov', 'rigmoc', 'rigmoi', 'paymov')))
        tables = cursor.fetchall()
        if len(tables) != 5:
            raise ValueError('Azienda incompleta: mancano tabelle del nucleo fiscale.')
        cursor.execute(f'SELECT tipdoc AS type, COUNT(*) AS documents, '
                       f'SUM(id_con>0) AS linked FROM {p}tesdoc GROUP BY tipdoc ORDER BY tipdoc')
        documents = cursor.fetchall()
        cursor.execute(f'SELECT COUNT(*) AS n FROM {p}tesmov')
        entries = cursor.fetchone()['n']
        cursor.execute(f'SELECT t.id_tes, COUNT(r.id_rig) AS line_count, '
                       f"COALESCE(SUM(CASE WHEN r.darave='D' THEN r.import WHEN r.darave='A' THEN -r.import ELSE 0 END),0) AS difference "
                       f'FROM {p}tesmov t LEFT JOIN {p}rigmoc r ON r.id_tes=t.id_tes '
                       f'GROUP BY t.id_tes HAVING line_count=0 OR difference<>0')
        unbalanced = cursor.fetchall()
        cursor.execute(f'SELECT d.id_tes, d.id_con FROM {p}tesdoc d '
                       f'LEFT JOIN {p}tesmov t ON t.id_tes=d.id_con WHERE d.id_con>0 AND t.id_tes IS NULL')
        orphan_documents = cursor.fetchall()
        cursor.execute(f'SELECT id_doc, COUNT(*) AS occurrences FROM {p}tesmov '
                       'WHERE id_doc>0 GROUP BY id_doc HAVING COUNT(*)>1')
        duplicate_references = cursor.fetchall()
        cursor.execute(f'SELECT COUNT(*) AS n FROM {p}paymov')
        payment_rows = cursor.fetchone()['n']
        cursor.execute(f'SELECT p.id FROM {p}paymov p LEFT JOIN {p}rigmoc d ON d.id_rig=p.id_rigmoc_doc '
                       f'LEFT JOIN {p}rigmoc r ON r.id_rig=p.id_rigmoc_pay '
                       'WHERE (p.id_rigmoc_doc>0 AND d.id_rig IS NULL) OR '
                       '(p.id_rigmoc_pay>0 AND r.id_rig IS NULL)')
        orphan_payments = cursor.fetchall()
    return {'company_id': company_id, 'tables': tables, 'document_types': documents,
            'accounting_entries': entries, 'payment_rows': payment_rows,
            'unbalanced_entries': unbalanced, 'orphan_document_links': orphan_documents,
            'repeated_document_references_to_review': duplicate_references,
            'orphan_payment_links': orphan_payments,
            'transactional_tables': all(t['engine'] == 'InnoDB' for t in tables),
            'has_data_for_flow_validation': bool(documents and entries),
            'note': 'Diagnostica di sola lettura. Riferimenti ripetuti richiedono analisi: non provano da soli una doppia contabilizzazione. Nessuna certificazione del ciclo operativo.'}
