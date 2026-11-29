"""Allocate booked invoice amounts and cumulative payments in integer cents."""
from collections import defaultdict
from decimal import Decimal
import re
from fractions import Fraction


def cumulative_shares(weights, cents):
    """Highest-averages apportionment, starting at each recipient's lower quota.

    A fixed tie order and a monotone cumulative allocation make two partial
    payments add up to the same amounts as one payment, including at year end.
    """
    total = sum(weights.values())
    shares = {key: cents * weight // total for key, weight in weights.items()}
    for _ in range(cents - sum(shares.values())):
        key = max(sorted(weights), key=lambda k: Fraction(weights[k], shares[k] + 1))
        shares[key] += 1
    return shares


def invoice_gross_lines(detail):
    """Use the posted VAT per tax code, including its actual rounding."""
    by_vat = defaultdict(dict)
    gross = {}
    for line in detail.get("lines", []):
        if line["type"] != 0 or line["net"] <= 0 or not line["account"]:
            return {}
        by_vat[line["vat"]][line["id"]] = line["net"]
        gross[line["id"]] = line["net"]
    taxes = {v["vat"]: v for v in detail.get("tax", [])}
    if taxes.keys() != by_vat.keys():
        return {}
    for code, net in by_vat.items():
        vat = taxes[code]
        if sum(net.values()) != vat["base"] or vat["tax"] < 0:
            return {}
        for line_id, tax in cumulative_shares(net, vat["tax"]).items():
            gross[line_id] += tax
    return gross


def invoice_allocation(row, detail, rules, gross):
    if not gross or row.get("previous_paid") is None or int(row.get("adjusted") or 0):
        return {}
    weights = defaultdict(int)
    for line in detail["lines"]:
        area = rules.get(("line", line["id"])) or rules.get(("account", line["account"]))
        if not area:
            return {}
        weights[area] += gross[line["id"]]
    total = sum(weights.values())
    flow = Decimal(row["flow"])
    before = int(Decimal(row["previous_paid"]) * 100)
    after = before + int(abs(flow) * 100)
    if before < 0 or after > total or total != Decimal(row["due_total"]) * 100:
        return {}
    previous = cumulative_shares(weights, before)
    current = cumulative_shares(weights, after)
    sign = 1 if flow > 0 else -1
    return {area: Decimal(sign * (current[area] - previous[area])).scaleb(-2)
            for area in sorted(weights) if current[area] != previous[area]}

def declared_shares(values, amount):
    """Keep operator-entered magnitudes positive in storage and reconcile to the payment."""
    shares = {}
    for area, value in values.items():
        if not value:
            continue
        if not re.fullmatch(r"[0-9]{1,12}([.,][0-9]{1,2})?", value):
            raise ValueError("Inserisci importi positivi con al massimo due decimali.")
        part = Decimal(value.replace(",", "."))
        if part:
            shares[area] = part
    if not shares or sum(shares.values()) != abs(amount):
        raise ValueError("La somma delle quote deve coincidere con l’importo del movimento.")
    return shares
