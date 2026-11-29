from functools import lru_cache
from hashlib import sha256
from pathlib import Path

from django import template
from django.contrib.staticfiles import finders
from django.templatetags.static import static

register = template.Library()


@lru_cache(maxsize=64)
def asset_digest(path, modified_ns, size):
    return sha256(path.read_bytes()).hexdigest()[:12]


@register.simple_tag
def workspace_asset(name):
    url = static(name)
    source = finders.find(name)
    if not source:
        return url
    path = Path(source)
    try:
        metadata = path.stat()
        digest = asset_digest(path, metadata.st_mtime_ns, metadata.st_size)
    except OSError:
        return url
    separator = '&' if '?' in url else '?'
    return f'{url}{separator}v={digest}'
