from pathlib import Path

from django.conf import settings
from django.db import migrations, models
import django.db.models.deletion


def create_ledger(apps, schema_editor):
    if schema_editor.connection.vendor == 'postgresql':
        path = Path(settings.BASE_DIR) / 'finance' / 'postgresql' / 'schema.sql'
        with schema_editor.connection.cursor() as cursor:
            cursor.execute(path.read_text(encoding='utf-8'))


class Migration(migrations.Migration):
    dependencies = [('core', '0040_meta_social_connection'), migrations.swappable_dependency(settings.AUTH_USER_MODEL)]

    operations = [
        migrations.CreateModel(name='AccountingBook', fields=[
            ('organization', models.OneToOneField(on_delete=django.db.models.deletion.PROTECT, primary_key=True,
                                                  serialize=False, to='core.organization')),
            ('name', models.CharField(max_length=50)),
            ('tax', models.CharField(max_length=16)),
            ('vat', models.CharField(blank=True, max_length=11)),
            ('created_at', models.DateTimeField(auto_now_add=True)),
            ('created_by', models.ForeignKey(on_delete=django.db.models.deletion.PROTECT, to=settings.AUTH_USER_MODEL)),
        ]),
        migrations.RunPython(create_ledger),
    ]
