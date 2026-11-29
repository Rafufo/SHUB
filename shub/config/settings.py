import os
from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent.parent
DEBUG = os.environ.get('SHUB_ENV', 'development') == 'development'
SECRET_KEY = os.environ.get('SHUB_SECRET_KEY', '')
if not SECRET_KEY:
    if not DEBUG:
        raise RuntimeError('SHUB_SECRET_KEY obbligatoria fuori dallo sviluppo')
    SECRET_KEY = 'development-only-never-deploy-this-key'
ALLOWED_HOSTS = os.environ.get('SHUB_ALLOWED_HOSTS', 'localhost,127.0.0.1').split(',')
SHUB_PUBLIC_ORIGIN = os.environ.get('SHUB_PUBLIC_ORIGIN', '').strip().rstrip('/')
INSTALLED_APPS = [
    'django.contrib.auth', 'django.contrib.contenttypes',
    'django.contrib.sessions', 'django.contrib.messages',
    'django.contrib.staticfiles', 'core',
]
MIDDLEWARE = [
    'django.middleware.security.SecurityMiddleware',
    'django.contrib.sessions.middleware.SessionMiddleware',
    'django.middleware.common.CommonMiddleware',
    'django.middleware.csrf.CsrfViewMiddleware',
    'django.contrib.auth.middleware.AuthenticationMiddleware',
    'django.middleware.clickjacking.XFrameOptionsMiddleware',
]
ROOT_URLCONF = 'config.urls'
TEMPLATES = [{
    'BACKEND': 'django.template.backends.django.DjangoTemplates',
    'APP_DIRS': True,
    'OPTIONS': {'context_processors': [
        'django.template.context_processors.request',
        'django.contrib.auth.context_processors.auth',
    ]},
}]
AUTH_PASSWORD_VALIDATORS = [
    {'NAME': 'django.contrib.auth.password_validation.UserAttributeSimilarityValidator'},
    {'NAME': 'django.contrib.auth.password_validation.MinimumLengthValidator'},
    {'NAME': 'django.contrib.auth.password_validation.CommonPasswordValidator'},
    {'NAME': 'django.contrib.auth.password_validation.NumericPasswordValidator'},
]
WSGI_APPLICATION = 'config.wsgi.application'
DATABASES = {'default': {'ENGINE': 'django.db.backends.sqlite3', 'NAME': BASE_DIR / 'local.sqlite3'}}
if os.environ.get('SHUB_DB_NAME'):
    DATABASES['default'] = {
        'ENGINE': 'django.db.backends.postgresql',
        'NAME': os.environ['SHUB_DB_NAME'],
        'USER': os.environ['SHUB_DB_USER'],
        'PASSWORD': os.environ['SHUB_DB_PASSWORD'],
        'HOST': os.environ.get('SHUB_DB_HOST', '127.0.0.1'),
        'PORT': os.environ.get('SHUB_DB_PORT', '5432'),
    }
if not DEBUG and DATABASES['default']['ENGINE'].endswith('sqlite3'):
    raise RuntimeError('Configurare PostgreSQL fuori dallo sviluppo')
LANGUAGE_CODE = 'it-it'
TIME_ZONE = 'Europe/Rome'
USE_TZ = True
STATIC_URL = 'static/'
STATIC_ROOT = BASE_DIR / 'staticfiles'
DEFAULT_AUTO_FIELD = 'django.db.models.BigAutoField'
SESSION_COOKIE_HTTPONLY = True
SESSION_COOKIE_SECURE = not DEBUG
CSRF_COOKIE_SECURE = not DEBUG
SECURE_SSL_REDIRECT = not DEBUG
SECURE_HSTS_SECONDS = 31536000 if not DEBUG else 0
SECURE_CONTENT_TYPE_NOSNIFF = True
X_FRAME_OPTIONS = 'DENY'
PRIVATE_DOCUMENT_ROOT = BASE_DIR / 'private' / 'documents'
MAIL_KEY_PATH = BASE_DIR / 'private' / 'smtp.key'
DOCUMENT_MAX_BYTES = 20 * 1024 * 1024
