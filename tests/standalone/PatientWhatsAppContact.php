<?php

use App\Services\PatientWhatsAppContact as Contact;

require __DIR__.'/../../app/Services/SettingsService.php';
require __DIR__.'/../../app/Services/PatientWhatsAppContact.php';

$checks = 0;
$check = static function (bool $yes, string $label) use (&$checks): void {
    if (!$yes) {
        throw new RuntimeException($label);
    }
    ++$checks;
};

foreach (['  +١١١ (۱٢۳) ٤٥-۶٧ ', '111.123.4567', '+1111234567'] as $typed) {
    $check(Contact::normalize($typed) === '+1111234567', 'Equivalent Arabic, Persian and Latin digits');
}
foreach (['', ' ', '1234567', '1234567890123456', '1234x5678', '+11+12345678'] as $invalid) {
    $check(Contact::normalize($invalid) === null, 'Invalid number');
}
$patient = ['id'=>23, 'clinic_id'=>5, 'phone'=>'0123456789', 'first_name'=>'مثال', 'updated_at'=>'2026-12-20 10:00:00'];
$address = ['id'=>32, 'patient_id'=>23, 'clinic_id'=>5, 'wa_number'=>'1111234567', 'bsuid'=>'A',
    'parent_bsuid'=>'B', 'username'=>'C', 'resolution_status'=>'verified', 'verified_at'=>'2026-12-20 10:00:00'];
$same = array_replace($address, Contact::changes($address, '+1111234567'));
foreach (['bsuid','parent_bsuid','username'] as $field) {
    $check($same[$field] === $address[$field], 'Reformatting keeps the same account');
    foreach (['1111234567', null, ''] as $old) {
        $changed = array_replace($address, Contact::changes(['wa_number'=>$old] + $address, '+1113333333'));
        $check($changed[$field] === null && $changed['resolution_status'] === 'pending' && $changed['verified_at'] === null,
            'Replacing the address detaches the previous account');
    }
}
$check(Contact::changes(null, '+1113333333')['wa_number'] === '+1113333333', 'First registration');
$stamp = Contact::revision($patient, $address);
$check((bool) preg_match('/^[0-9a-f]{64}$/D', $stamp), 'Only an opaque revision goes to the client');
$check(Contact::revision(array_reverse($patient) + ['creator_first_name'=>'Test','creator_last_name'=>'Staff'],
    array_reverse($address)) === $stamp, 'Lookup labels and result column order are incidental');
foreach (array_keys($patient) as $field) {
    $check(Contact::revision([$field=>'new'] + $patient, $address) !== $stamp, 'Patient changed');
}
foreach (array_keys($address) as $field) {
    $check(Contact::revision($patient, [$field=>'new'] + $address) !== $stamp, 'Contact changed');
}
$check(Contact::revision($patient, null) !== $stamp, 'Contact created or removed');
echo "Patient WhatsApp contact: $checks checks passed\n";
