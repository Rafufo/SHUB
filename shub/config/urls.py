from django.http import JsonResponse
from django.urls import path,include
from core import views
from core import documents
from core import document_reading
from core import cases
from core import finance


def health(request):
    return JsonResponse({'service': 'shub', 'status': 'ok'})


from core.ledger import ledger
from core.treasury import treasury, cashbook

from core.reconcile import reconcile, reconciliation_period

from core.book_reports import report
from core.closing import close_year
from core.cash_report import cash_report
from core.cash_sources import cash_sources
from core.annual_filing import annual_filing
from core.annual_deposit import annual_deposit
from core.fiscal import fiscal_workspace
from core.sdi import sdi_workspace
from core.sdi_transport import configure_channel
from core.social_report import social_report
from core.closing_adjustments import adjustments
from core.campaigns import campaigns
from core.five_mille import five_mille
from core.public_support import public_support
from core.volunteers import volunteers
from core.personnel import personnel
from core.projects import projects
from core.funding import funding
from core.timesheets import timesheets
from core.agenda import agenda
from core.ets_profile import ets_profile
from core.crm import crm
from core import audience_views
from core.connectors import connectors
from core import culture_views
from core import organization_settings
from core import funding_application
from core import meta_connection


urlpatterns = [
    path('organizations/<uuid:organization_id>/lettura-pdf/<uuid:version_id>/', document_reading.reading_page, name='document-reading'),
    path('api/organizations/<uuid:organization_id>/lettura-pdf/<uuid:version_id>/', document_reading.reading_api, name='document-reading-api'),
    path('organizations/<uuid:organization_id>/configurazioni/', organization_settings.settings_home, name='organization-settings'),
    path('organizations/<uuid:organization_id>/configurazioni/posta/ricerca/', organization_settings.mail_autoconfig,
         name='organization-mail-autoconfig'),
    path('organizations/<uuid:organization_id>/guida/', views.organization_guide, name='organization-guide'),
    path('organizations/<uuid:organization_id>/adempimenti/sdi/', sdi_workspace, name='sdi-workspace'),
    path('organizations/<uuid:organization_id>/adempimenti/sdi/canale/', configure_channel, name='sdi-channel'),
    path('organizations/<uuid:organization_id>/adempimenti/<slug:area>/', fiscal_workspace, name='fiscal-workspace'),
    path('organizations/<uuid:organization_id>/profilo-ets/', ets_profile, name='ets-profile'),
    path('',include('core.team_urls')),
    path('',include('core.operations_urls')),
    path('',include('core.vertical_urls')),
    path('organizations/<uuid:organization_id>/crm/',crm,name='crm'),
    path('organizations/<uuid:organization_id>/crm/ricerca/',audience_views.research,name='audience-research'),
    path('organizations/<uuid:organization_id>/crm/ricerca/<uuid:job_id>/',audience_views.research,name='audience-research-job'),
    path('organizations/<uuid:organization_id>/crm/opportunita/<int:opportunity_id>/',audience_views.research,name='audience-opportunity'),
    path('organizations/<uuid:organization_id>/crm/opportunita/<int:opportunity_id>/candidatura/',funding_application.application_page,name='funding-application'),
    path('organizations/<uuid:organization_id>/crm/social/',audience_views.social,name='audience-social'),
    path('organizations/<uuid:organization_id>/crm/social/meta/collega/',meta_connection.start,name='meta-start'),
    path('organizations/<uuid:organization_id>/crm/social/meta/profili/',meta_connection.select,name='meta-select'),
    path('organizations/<uuid:organization_id>/crm/social/meta/conferma/',meta_connection.connect,name='meta-connect'),
    path('connettori/meta/ritorno/',meta_connection.callback,name='meta-callback'),
    path('organizations/<uuid:organization_id>/crm/social/post/<int:post_id>/',audience_views.social,name='audience-social-post'),
    path('organizations/<uuid:organization_id>/crm/social/report/<uuid:job_id>/',audience_views.social,name='audience-social-job'),
    path('organizations/<uuid:organization_id>/crm/<uuid:contact_id>/',crm,name='crm-contact'),
    path('organizations/<uuid:organization_id>/connettori/',connectors,name='connectors'),
    path('organizations/<uuid:organization_id>/connettori/sincronizzazioni/',culture_views.profiles,name='culture-sync'),
    path('organizations/<uuid:organization_id>/connettori/drive/<int:link_id>/',culture_views.archive,name='culture-drive'),
    path('organizations/<uuid:organization_id>/connettori/wordpress/<uuid:record_id>/',culture_views.publish,name='culture-wordpress'),
    path('organizations/<uuid:organization_id>/ordini-web/',culture_views.orders,name='culture-orders'),
    path('organizations/<uuid:organization_id>/ordini-web/<int:order_id>/',culture_views.orders,name='culture-order'),
    path('organizations/<uuid:organization_id>/agenti/',culture_views.agents,name='culture-agents'),
    path('organizations/<uuid:organization_id>/agenti/<uuid:job_id>/',culture_views.agents,name='culture-agent-job'),
    path('organizations/<uuid:organization_id>/connettori/<uuid:batch_id>/',connectors,name='connector-batch'),
    path('organizations/<uuid:organization_id>/agenda/',agenda,name='agenda'),
    path('organizations/<uuid:organization_id>/timesheet/',timesheets),
    path('organizations/<uuid:organization_id>/timesheet/<uuid:sheet_id>/',timesheets),
    path('organizations/<uuid:organization_id>/progetti/',projects,name='projects'),
    path('organizations/<uuid:organization_id>/progetti/<int:project_id>/',projects,name='project-detail'),
    path('organizations/<uuid:organization_id>/progetti/<int:project_id>/finanziatori/<int:award_id>/',funding,name='project-funding'),
    path('organizations/<uuid:organization_id>/personale/', personnel),
    path('organizations/<uuid:organization_id>/personale/<uuid:batch_id>/', personnel),
    path('organizations/<uuid:organization_id>/volontari/', volunteers),
    path('organizations/<uuid:organization_id>/volontari/<uuid:volunteer_id>/', volunteers),
    path('organizations/<uuid:organization_id>/volontari/<uuid:volunteer_id>/rimborsi/<uuid:claim_id>/', volunteers),
    path('organizations/<uuid:organization_id>/trasparenza/', public_support),
    path('organizations/<uuid:organization_id>/cinque-per-mille/', five_mille),
    path('organizations/<uuid:organization_id>/cinque-per-mille/<int:grant_id>/', five_mille),
    path('organizations/<uuid:organization_id>/raccolte/', campaigns),
    path('organizations/<uuid:organization_id>/raccolte/<int:campaign_id>/', campaigns),
    path('organizations/<uuid:organization_id>/contabilita/rendiconto/origini/', cash_sources, name='cash-sources'),
    path('organizations/<uuid:organization_id>/contabilita/rendiconto/pratica/', annual_filing, name='annual-filing'),
    path('organizations/<uuid:organization_id>/contabilita/rendiconto/deposito/', annual_deposit, name='annual-deposit'),
    path('organizations/<uuid:organization_id>/contabilita/rendiconto/sociale/', social_report, name='social-report'),
    path('organizations/<uuid:organization_id>/contabilita/rendiconto/',cash_report),
    path('organizations/<uuid:organization_id>/contabilita/chiusura/',close_year),
    path('organizations/<uuid:organization_id>/contabilita/chiusura/assestamenti/', adjustments, name='closing-adjustments'),
    path('organizations/<uuid:organization_id>/contabilita/prospetti/<slug:kind>/',report),
    path('organizations/<uuid:organization_id>/tesoreria/riconciliazione/periodo/',reconciliation_period),
    path('organizations/<uuid:organization_id>/tesoreria/riconciliazione/',reconcile),
    path('organizations/<uuid:organization_id>/tesoreria/giornale/',cashbook),
    path('organizations/<uuid:organization_id>/tesoreria/',treasury),
    path('organizations/<uuid:organization_id>/contabilita/',ledger,name='ledger'),
    path('organizations/<uuid:organization_id>/prestiti/',finance.loans),
    path('organizations/<uuid:organization_id>/contributi/',finance.grants),
    path('organizations/<uuid:organization_id>/attivita/',finance.activities),
    path('organizations/<uuid:organization_id>/donazioni/',finance.gifts),
    path('organizations/<uuid:organization_id>/donazioni/ricevute/<int:receipt_id>/',finance.gifts),
    path('organizations/<uuid:organization_id>/quote/',finance.fees),
    path('organizations/<uuid:organization_id>/quote/ricevute/<int:receipt_id>/',finance.fees),
    path('organizations/<uuid:organization_id>/fatture/', finance.workspace,name='finance-workspace'),
    path('organizations/<uuid:organization_id>/fatture/attiva/', finance.activate, name='finance-activate'),
    path('api/organizations/<uuid:organization_id>/fatture/', finance.api),
    path('', views.workspace),
    path('health/', health),
    path('api/organizations/<uuid:organization_id>/scrivania/', finance.desk_dues),
    path('api/session/', views.session),
    path('api/login/', views.sign_in),
    path('api/logout/', views.sign_out),
    path('api/organizations/', views.organizations),
    path('api/organizations/<uuid:organization_id>/', views.organization_detail),
    path('api/organizations/<uuid:organization_id>/documents/', documents.documents),
    path('api/organizations/<uuid:organization_id>/cases/', cases.cases),
    path('api/organizations/<uuid:organization_id>/cases/<uuid:case_id>/', cases.detail),
    path('api/organizations/<uuid:organization_id>/cases/<uuid:case_id>/export/', cases.export),
    path('api/organizations/<uuid:organization_id>/documents/<uuid:document_id>/', documents.versions),
    path('api/organizations/<uuid:organization_id>/documents/<uuid:document_id>/versions/<uuid:version_id>/download/', documents.download, name='document-download'),
]
