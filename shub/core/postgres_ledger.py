import json
import os
from functools import lru_cache
from pathlib import Path

from django.conf import settings
from django.db import connection, transaction
from psycopg import sql

from .access import AccountingNotLinked
from .models import AccountingBook, AuditEvent, Membership, Organization


SCHEMA = 'shub_ledger'
REFERENCE_TABLES = frozenset({
    'gaz_aziend', 'gaz_config', 'gaz_country', 'gaz_001aliiva', 'gaz_001pagame', 'gaz_001caucon', 'gaz_001caucon_rows',
})


def enabled():
    return (connection.vendor == 'postgresql' and bool(os.environ.get('SHUB_LEDGER_USER'))
            and bool(os.environ.get('SHUB_LEDGER_PASSWORD')))


def ledger_connection(organization_id):
    if not AccountingBook.objects.filter(organization_id=organization_id).exists():
        raise AccountingNotLinked(organization_id)
    database = settings.DATABASES['default']
    return {'backend': 'postgresql', 'organization': str(organization_id), 'database': database['NAME'],
            'host': database.get('HOST') or '127.0.0.1', 'port': database.get('PORT') or '5432',
            'user': os.environ['SHUB_LEDGER_USER'], 'password': os.environ['SHUB_LEDGER_PASSWORD']}


@lru_cache(maxsize=1)
def reference_data():
    path = Path(settings.BASE_DIR) / 'finance' / 'postgresql' / 'reference.json'
    return json.loads(path.read_text(encoding='utf-8'))


def seed_book(cursor, organization_id, identity):
    cursor.execute("SELECT current_setting('shub.organization', true)")
    previous_scope = cursor.fetchone()[0] or ''
    cursor.execute("SELECT set_config('shub.organization', %s, true)", [str(organization_id)])
    for table, rows in reference_data().items():
        batches = {}
        for values in rows:
            if table == 'gaz_aziend':
                values = {**values, 'ragso1': identity['name'], 'codfis': identity['tax'], 'pariva': identity['vat']}
            batches.setdefault(tuple(values), []).append(tuple(values.values()))
        for columns, values in batches.items():
            insert = sql.SQL('INSERT INTO {}.{} ({}) VALUES ({})').format(
                sql.Identifier(SCHEMA), sql.Identifier(table), sql.SQL(', ').join(sql.Identifier(name.lower()) for name in columns),
                sql.SQL(', ').join([sql.Placeholder()] * len(columns)),
            )
            cursor.executemany(insert, values)
    cursor.execute("SELECT set_config('shub.organization', %s, true)", [previous_scope])


def provision(member, identity):
    with transaction.atomic():
        organization = Organization.objects.select_for_update().get(pk=member.organization_id)
        if not Membership.objects.filter(organization=organization, user_id=member.user_id,
                                         user__is_active=True, active=True, role='owner').exists():
            raise PermissionError('Solo il responsabile può attivare la contabilità.')
        book, created = AccountingBook.objects.get_or_create(organization=organization,
            defaults={**identity, 'created_by_id': member.user_id})
        if created:
            with connection.cursor() as cursor:
                seed_book(cursor, organization.pk, identity)
            AuditEvent.objects.create(organization=organization, actor_id=member.user_id,
                                      action='accounting.activated', target=str(book.pk))
        return book


def grant_runtime_access(cursor, role):
    cursor.execute('''SELECT rolcanlogin AND NOT (rolsuper OR rolbypassrls OR rolcreaterole OR rolcreatedb)
                      AND NOT EXISTS (SELECT 1 FROM pg_auth_members WHERE member=r.oid)
                      FROM pg_roles r WHERE rolname=%s''', [role])
    configuration = cursor.fetchone()
    if not configuration or not configuration[0]:
        raise ValueError('Usa un ruolo PostgreSQL dedicato con privilegi limitati.')
    schema, grantee = sql.Identifier(SCHEMA), sql.Identifier(role)
    cursor.execute(sql.SQL('GRANT USAGE ON SCHEMA {} TO {}').format(schema, grantee))
    cursor.execute(sql.SQL('GRANT SELECT ON ALL TABLES IN SCHEMA {} TO {}').format(schema, grantee))
    cursor.execute(sql.SQL('GRANT USAGE ON ALL SEQUENCES IN SCHEMA {} TO {}').format(schema, grantee))
    cursor.execute('SELECT tablename FROM pg_tables WHERE schemaname=%s', [SCHEMA])
    writable = [sql.Identifier(SCHEMA, name) for (name,) in cursor.fetchall() if name not in REFERENCE_TABLES]
    if writable:
        cursor.execute(sql.SQL('GRANT INSERT, UPDATE ON {} TO {}').format(sql.SQL(', ').join(writable), grantee))
