from django import template

from core.finance import book_display_name

register = template.Library()
register.filter('book_name', book_display_name)
