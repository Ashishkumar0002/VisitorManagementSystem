<?php
// Standalone helper regression test: no real account/database or network needed.
require_once __DIR__ . '/../src/password_auth.php';
require_once __DIR__ . '/../src/report_filters.php';

function expect($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}

function rejects_date($query) {
    try {
        vms_report_range($query);
    } catch (InvalidArgumentException $e) {
        return true;
    }
    return false;
}

$sample = 'SyntheticFixtureOnly-12';
$hash = password_hash($sample, PASSWORD_DEFAULT);
putenv('VMS_ALLOW_LEGACY_PASSWORDS=0');
expect(vms_verify_password($hash, $sample)['verified'], 'Valid hash rejected');
expect(!vms_verify_password($hash, 'wrong')['verified'], 'Invalid password accepted');
expect(!vms_verify_password($hash, $hash)['verified'], 'Pass-the-hash accepted');
expect(!vms_verify_password($sample, $sample)['verified'], 'Legacy accepted without opt-in');
putenv('VMS_ALLOW_LEGACY_PASSWORDS=1');
expect(vms_verify_password($sample, $sample)['upgrade'], 'Verified legacy fixture not marked for upgrade');
expect(!vms_verify_password($sample, 'wrong')['verified'], 'Legacy wrong password accepted');
expect(!vms_verify_password(str_repeat('a', 32), str_repeat('a', 32))['verified'], 'Encoded digest accepted as legacy');
putenv('VMS_ALLOW_LEGACY_PASSWORDS');

expect(vms_report_range([]) === ['', ''], 'Empty range failed');
expect(vms_report_range(['from_date'=>'2024-02-29']) === ['2024-02-29', ''], 'Leap day rejected');
expect(vms_report_range(['from_date'=>'2026-12-25','to_date'=>'2026-12-27']) === ['2026-12-25','2026-12-27'], 'Valid range rejected');
expect(rejects_date(['from_date'=>'2026-02-29']), 'Invalid day accepted');
expect(rejects_date(['from_date'=>'2026-12-27','to_date'=>'2026-12-25']), 'Reversed dates accepted');
expect(rejects_date(['from_date'=>"2026-12-25' OR 1=1 --"]), 'Injection-like date accepted');
expect(rejects_date(['from_date'=>['2026-12-25']]), 'Array date accepted');
echo "14 helper regression checks passed.\n";
