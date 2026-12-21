"""Free events (local test WP on :8098): validation without billing address, payment and HEMA Ratings ID.

Run:  <venv-with-playwright>/python tests/free_event_test.py
"""
import sys
from wphelper import php_json

results = []


def ok(name, cond, info=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{info}]" if info and not cond else ""))


res = php_json(r"""
$base = swpa_event_template();
$free = ['day_prices' => [], 'rank_fee' => 0, 'shirt' => ['on' => false] + swpa_shirt_defaults(), 'hr_ask' => true, 'emergency' => true, 'emergency_optional' => false];
foreach ($free['items'] ?? $base['items'] as $k => $it) { $items[$k] = ['price' => 0] + $it; }
$free['items'] = array_values($items ?? []);
$cfgFree = $free + $base;
$cfgPaid = $base;
$in = ['first' => 'Test', 'last' => 'Person', 'email' => 'test@example.invalid', 'club' => 'Testclub',
       'ddhf' => '', 'items' => [$cfgFree['items'][0]['key'] ?? ''], 'consents' => []];
[$dF, $eF] = swpa_reg_validate($cfgFree, $in, 'de');
$cfgNoHr = $cfgFree; foreach ($cfgNoHr['items'] as $i => $it) { $cfgNoHr['items'][$i]['ddhf'] = false; }
[, $eN] = swpa_reg_validate($cfgNoHr, $in, 'de');
[$dP, $eP] = swpa_reg_validate($cfgPaid, $in, 'de');
echo json_encode([
  'free' => swpa_event_free($cfgFree), 'paid' => swpa_event_free($cfgPaid),
  'free_no_bill_err' => !isset($eF['bill_name']) && !isset($eF['bill_street']), 'paid_bill_err' => isset($eP['bill_name']),
  'free_no_pay_err' => !isset($eF['payment']), 'free_hr_err_with_ddhf' => isset($eF['hr_id']), 'free_no_hr_err_without_ddhf' => !isset($eN['hr_id']),
  'paid_hr_err' => isset($eP['hr_id']),
  'free_no_nat_err' => !isset($eF['nationality']), 'paid_nat_err' => isset($eP['nationality']),
  'free_no_ddhf_err' => !isset($eF['ddhf']), 'free_no_ec_err' => !isset($eF['ec_name']),
  'free_payment_transfer' => $dF['payment'] === 'transfer',
]);""")

for k, v in res.items():
    ok(k, v is True or (k == "paid" and v is False))
ok("free event detected", res["free"] is True)
ok("paid event not free", res["paid"] is False)

fails = [n for n, c in results if not c]
print(f"\n{len(results) - len(fails)}/{len(results)} passed")
sys.exit(1 if fails else 0)
