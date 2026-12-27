<?php
// Offline synthetic rendering checks for treatment cancellation/reopening impact review across roles and locales.
if (PHP_SAPI !== 'cli') exit(2);
$argv[2] = 'recovery';
$locale = ($argv[1] ?? 'en') === 'ar' ? 'ar' : 'en';
require __DIR__ . '/TreatmentRecovery.php';
require_once APPPATH.'Helpers/settings_helper.php';
require_once APPPATH.'Services/MoneyTrailService.php';
require APPPATH . 'Services/ClinicalProcedureLifecycleService.php';
foreach (['ClinicalReview', 'Inventory'] as $group) {
    $translations[$group] = require APPPATH . "Language/$locale/$group.php";
}

$check = static function (bool $ok, string $why) use ($locale): void {
    if (!$ok) throw new RuntimeException("$locale: $why");
};
$parse = static function (string $html) use ($check): DOMXPath {
    if (str_contains($html, 'ClinicalReview.') || str_contains($html, 'Treatment.')) {
        throw new RuntimeException('Untranslated key in treatment/show: ' . $html);
    }
    $doc = new DOMDocument();
    $doc->loadHTML('<meta charset="utf-8">' . $html, LIBXML_NONET | LIBXML_NOERROR);
    return new DOMXPath($doc);
};

$baseTreatment = [
    'id' => 301, 'clinic_id' => 1, 'patient_id' => 101, 'patient_number' => 'PAT101',
    'first_name' => 'Demo', 'last_name' => 'One', 'treatment_id' => 'TRT-301',
    'treatment_type' => 'root_canal_molar', 'treatment_name' => 'Molar root canal',
    'tooth_number' => '36', 'status' => 'completed', 'start_date' => '2026-12-10',
    'end_date' => '2026-12-12', 'completion_date' => '2026-12-12 10:00:00',
    'estimated_duration' => 1, 'treating_user_id' => 7, 'treating_name_snapshot' => 'Doctor A',
    'treatment_description' => 'Root canal completed', 'examination_id' => 17, 'appointment_id' => 23,
];
$usage = [[
    'id' => 5, 'usage_date' => '2026-12-12', 'total_cost' => '18.50',
    'items_used' => json_encode([['item_name' => 'File pack', 'quantity_used' => 2]]),
    'notes' => 'Used',
]];
$moneyTrail = [
    'has_records' => true,
    'summary' => ['captured_charges' => 150.0, 'captured_charges_display' => 'ILS 150.00', 'charged' => 150.0, 'paid' => 50.0, 'balance_due' => 100.0, 'provider_remaining' => 25.0],
    'charge_lines' => [['id' => 2, 'patient_id' => 101, 'treatment_id' => 301, 'status' => 'invoiced', 'currency' => 'ILS', 'net_production_amount' => '150.00', 'finance_id' => 91, 'procedure_name' => 'Molar root canal']],
    'finance_rows' => [
        ['id' => 81, 'patient_id' => 101, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-081', 'payment_status' => 'paid', 'amount_paid' => '999.00', 'balance_due' => '0.00', 'booked_currency' => 'ILS', 'context_note' => 'examination'],
        ['id' => 91, 'patient_id' => 101, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-091', 'payment_status' => 'partial', 'amount_paid' => '50.00', 'balance_due' => '100.00', 'booked_currency' => 'ILS', 'context_note' => 'clinical_charge_line'],
    ],
    'payment_rows' => [
        ['id' => 10, 'finance_id' => 91, 'type' => 'payment', 'amount' => '50.00', 'payment_date' => '2026-12-12', 'payment_method' => 'cash'],
    ],
    'provider_payouts' => [
        ['id' => 4, 'finance_id' => 81, 'patient_id' => 101, 'currency' => 'ILS', 'provider_share_amount' => '999.00', 'provider_paid_amount' => '999.00', 'provider_balance_due' => '0.00', 'status' => 'paid'],
        ['id' => 5, 'finance_id' => 91, 'patient_id' => 101, 'currency' => 'ILS', 'provider_share_amount' => '45.00', 'provider_paid_amount' => '20.00', 'provider_balance_due' => '25.00', 'status' => 'partial'],
    ],
    'inventory_usage_rows' => $usage,
];

$fullData = [
    'treatment' => $baseTreatment,
    'careMode' => 'supplement',
    'removable' => false,
    'examination_target' => 'examination/17',
    'appointment_target' => 'appointment/23',
    'usage_records' => $usage,
    'charge_line' => ['id' => 2, 'status' => 'invoiced', 'currency' => 'ILS', 'net_production_amount' => '150.00', 'finance_id' => 91, 'provider_name_snapshot' => 'Doctor A'],
    'charge_protected' => true,
    'procedure_lifecycle' => ['id' => 4, 'status' => 'completed', 'procedure_name' => 'Molar root canal', 'tooth_numbers' => '36'],
    'money_trail' => $moneyTrail,
];

// 1. Authorized full viewer sees stock, invoice 91, paid shares, and permitted links — never unrelated invoice 81 payout inside review panel.
$permissionMode = 'all';
$xp = $parse(view('treatment/show', $fullData));
$check(!$xp->evaluate('boolean(//aside//details//a)'), 'Review links must remain visible');
$reviewHtml = $xp->evaluate('string(//aside/section[@aria-labelledby="treatment-review"])');
$check(str_contains($reviewHtml, lang('ClinicalReview.completedLocked')), 'Missing completed locked notice');
$check(str_contains($reviewHtml, lang('ClinicalReview.stockPreserved')), 'Missing stock preserved notice');
$check(str_contains($reviewHtml, lang('ClinicalReview.paymentsPreserved')), 'Missing payment preserved notice');
$check(str_contains($reviewHtml, lang('ClinicalReview.paidSharesPreserved')), 'Missing paid share preserved notice');
$check(str_contains($reviewHtml, 'INV-091') && str_contains($reviewHtml, '20.00 ILS'), 'Missing linked invoice/payout details');
$check(!str_contains($reviewHtml, '999.00') && !str_contains($reviewHtml, 'INV-081'), 'Unrelated exam invoice leaked into treatment impact panel');
$check($xp->evaluate('boolean(//aside/section[@aria-labelledby="treatment-review"]//a[contains(@href,"inventory/movements")])'), 'Missing inventory link');
$check($xp->evaluate('boolean(//aside/section[@aria-labelledby="treatment-review"]//a[contains(@href,"appointment/23")])'), 'Missing linked visit link');
$check($xp->evaluate('count(//aside//a[contains(@href,"examination/17")])') === 1.0, 'Expected one exam link');

// 2. Non-finance clinical viewer: hides all money, edit, and inventory links while keeping safe clinical guidance.
$permissionMode = 'history-view';
$xp = $parse(view('treatment/show', $fullData));
$reviewHtml = $xp->evaluate('string(//aside/section[@aria-labelledby="treatment-review"])');
$check(str_contains($reviewHtml, lang('ClinicalReview.completedLocked')), 'Missing completed locked notice for non-finance');
$check(str_contains($reviewHtml, lang('ClinicalReview.stockPreserved')), 'Missing stock notice for non-finance');
$check(!str_contains($reviewHtml, '150.00') && !str_contains($reviewHtml, '50.00') && !str_contains($reviewHtml, '20.00') && !str_contains($reviewHtml, 'INV-091'), 'Money leaked to non-finance user');
$check(!str_contains($reviewHtml, lang('ClinicalReview.paidSharesPreserved')) && !str_contains($reviewHtml, lang('ClinicalReview.paymentsPreserved')), 'Financial preservation hints leaked to non-finance user');
$check(!$xp->evaluate('boolean(//aside/section[@aria-labelledby="treatment-review"]//a[contains(@href,"finance/") or contains(@href,"/edit") or contains(@href,"inventory/")])'), 'Unauthorized link rendered');

// 3. Cancelled treatment + procedure reason opens impact panel automatically.
$permissionMode = 'all';
$cancelledData = [
    'treatment' => ['status' => 'cancelled', 'completion_date' => null] + $baseTreatment,
    'careMode' => 'review',
    'removable' => false,
    'usage_records' => [],
    'charge_line' => ['id' => 3, 'status' => 'planned', 'currency' => 'ILS', 'net_production_amount' => '75.00', 'finance_id' => null],
    'charge_protected' => false,
    'procedure_lifecycle' => ['id' => 4, 'status' => 'cancelled', 'status_reason' => 'Patient declined root canal', 'procedure_name' => 'Molar root canal', 'tooth_numbers' => '36'],
    'money_trail' => [],
];
foreach ([null, []] as $history) {
    $review = $parse(view('treatment/show', ['usage_records'=>$history] + $cancelledData))
        ->evaluate('string(//aside/section[@aria-labelledby="treatment-review"])');
    $check(str_contains($review, lang('ClinicalReview.effectsWithoutMaterials')), 'Missing cancellation guidance');
    foreach (['stock', 'stockPreserved', 'effects'] as $key) {
        $check(!str_contains($review, lang('ClinicalReview.'.$key)), 'Unverified material guidance');
    }
}
$xp = $parse(view('treatment/show', $cancelledData));
$check($xp->evaluate('boolean(//aside/section[@aria-labelledby="treatment-review" and not(@hidden)]/header/h2[@id="treatment-review"])'), 'Cancelled impact panel should open');
$check(str_contains($xp->evaluate('string(//aside/section[@aria-labelledby="treatment-review"])'), lang('ClinicalReview.closedLocked')), 'Missing closed locked notice');
$check(str_contains($xp->evaluate('string(//aside/section[@aria-labelledby="treatment-review"])'), lang('ClinicalReview.openChargeHint')), 'Missing open charge hint');
$check(str_contains($xp->evaluate('string(//aside)'), 'Patient declined root canal'), 'Missing recorded cancellation reason');

// 4. Write-off only (adjustment with amount_paid=150.00) must NOT be presented as collected/paid money anywhere on the page.
$makeInvoiceCase = static function (string $amountPaid, string $balanceDue, string $status, array $paymentRows, array $summaryExtra = [], array $payouts = []) use ($baseTreatment, $usage): array {
    $providerSummary = \App\Services\ProviderCurrencySummary::summarize($payouts);
    $normalizedPayments = array_map(static fn(array $row): array => $row + ['booked_unit' => 'ILS'], $paymentRows);
    $paidDisplay = isset($summaryExtra['paid'])
        ? \App\Services\ProviderCurrencySummary::native($summaryExtra['paid'], 'ILS')
        : \App\Services\ProviderCurrencySummary::native((float) $amountPaid, 'ILS');
    $refundDisplay = isset($summaryExtra['refunded']) && (float) $summaryExtra['refunded'] > 0.009
        ? \App\Services\ProviderCurrencySummary::native($summaryExtra['refunded'], 'ILS')
        : '—';
    return [
        'treatment' => $baseTreatment,
        'careMode' => 'supplement',
        'removable' => false,
        'usage_records' => $usage,
        'charge_line' => ['id' => 2, 'status' => 'invoiced', 'currency' => 'ILS', 'net_production_amount' => '150.00', 'finance_id' => 91],
        'charge_protected' => true,
        'money_trail' => [
            'has_records' => true,
            'summary' => array_replace([
                'captured_charges' => 150.0, 'captured_charges_display' => '150.00 ILS',
                'charged' => 150.0, 'charged_display' => '150.00 ILS',
                'paid' => (float) $amountPaid, 'paid_display' => $paidDisplay,
                'refunded' => 0.0, 'refunded_display' => $refundDisplay,
                'balance_due' => (float) $balanceDue, 'balance_due_display' => \App\Services\ProviderCurrencySummary::native((float) $balanceDue, 'ILS'),
                'provider_remaining' => $providerSummary['provider_remaining'] ?? 0.0,
                'provider_currency_summary' => $providerSummary,
            ], $summaryExtra),
            'finance_rows' => [[
                'id' => 91, 'patient_id' => 101, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-091',
                'payment_status' => $status, 'amount_paid' => $amountPaid, 'balance_due' => $balanceDue, 'booked_currency' => 'ILS',
                'total_amount' => '150.00',
            ]],
            'payment_rows' => $normalizedPayments,
            'provider_payouts' => $payouts,
        ],
    ];
};
$hasPaidDt = static function (DOMXPath $xp, string $scope = '//aside/section[@aria-labelledby="treatment-review"]'): bool {
    $nodes = $xp->query($scope . '//dt');
    $label = lang('UI.moneyTrailPaid');
    foreach ($nodes ?: [] as $node) {
        if (trim($node->textContent) === $label) return true;
    }
    return false;
};
$trailText = static fn(DOMXPath $xp): string => $xp->evaluate('string(//section[contains(@class,"clinical-money-trail")])');
$permissionMode = 'all';
$writeOff = $parse(view('treatment/show', $makeInvoiceCase('150.00', '0.00', 'paid', [
    ['id' => 20, 'finance_id' => 91, 'type' => 'adjustment', 'amount' => '150.00'],
])));
$writeOffReview = $writeOff->evaluate('string(//aside/section[@aria-labelledby="treatment-review"])');
$writeOffTrail = $trailText($writeOff);
$check(str_contains($writeOffReview, lang('ClinicalReview.adjustmentRecorded')), 'Write-off should show adjustment notice');
$check(str_contains($writeOffReview, lang('ClinicalReview.recordedSettled')), 'Write-off should not use Paid label');
$check(!$hasPaidDt($writeOff), 'Write-off must not be labeled Paid in review panel');
$check(!$hasPaidDt($writeOff, '//section[contains(@class,"clinical-money-trail")]'), 'Write-off must not be labeled Paid in money trail summary');
$check(str_contains($writeOffTrail, lang('Finance.totalSettled')) && !str_contains($writeOffTrail, lang('UI.moneyTrailPaid') . ' 150.00'), 'Money trail must distinguish settlement from Paid for write-off');
$check(!str_contains($writeOffReview, lang('ClinicalReview.paymentsPreserved')), 'Write-off must not claim collected payments preserved');

// 5. Reproducer A: Zero/invalid adjustment or payment rows must NOT count as proof of payment anywhere on the page.
foreach ([
    [['id' => 29, 'finance_id' => 91, 'type' => 'adjustment', 'amount' => '0.00']],
    [['id' => 30, 'finance_id' => 91, 'type' => 'payment', 'amount' => '0.00']],
    [['id' => 31, 'finance_id' => 91, 'type' => 'payment', 'amount' => 'invalid']],
    [['id' => 32, 'finance_id' => 91, 'type' => '', 'amount' => '50.00']],
    [['id' => 33, 'finance_id' => 91, 'type' => 'unknown_type', 'amount' => '50.00']],
] as $idx => $badRows) {
    $bad = $parse(view('treatment/show', $makeInvoiceCase('150.00', '0.00', 'paid', $badRows)));
    $badReview = $bad->evaluate('string(//aside/section[@aria-labelledby="treatment-review"])');
    $badTrail = $trailText($bad);
    $check(!$hasPaidDt($bad), "Case $idx must not show Paid in review panel");
    $check(!$hasPaidDt($bad, '//section[contains(@class,"clinical-money-trail")]'), "Case $idx must not show Paid in money trail");
    $check(str_contains($badReview, lang('ClinicalReview.recordedSettled')), "Case $idx should show recordedSettled");
    $check(!str_contains($badReview, lang('ClinicalReview.paymentsPreserved')), "Case $idx must not claim payments preserved");
    $check(str_contains($badTrail, lang('Finance.totalSettled')), "Case $idx money trail must use totalSettled");
}

// 6. Reproducer B: Void provider allocation must display 0.00 ILS remaining (via ProviderCurrencySummary::outstanding()).
$voidPayout = $parse(view('treatment/show', $makeInvoiceCase('0.00', '150.00', 'pending', [], [], [[
    'id' => 6, 'finance_id' => 91, 'patient_id' => 101, 'currency' => 'ILS',
    'provider_share_amount' => '70.00', 'provider_paid_amount' => '0.00', 'provider_balance_due' => '70.00',
    'status' => 'void',
]])));
$voidReview = $voidPayout->evaluate('string(//aside/section[@aria-labelledby="treatment-review"])');
$voidTrail = $trailText($voidPayout);
$check(str_contains($voidReview, lang('UI.moneyTrailProviderRemaining') . ' 0.00 ILS'), 'Review panel must zero void provider debt');
$check(!str_contains($voidReview, lang('UI.moneyTrailProviderRemaining') . ' 70.00 ILS'), 'Review panel must not show raw voided provider debt');
$check(str_contains($voidTrail, '0.00 ILS'), 'Money trail must zero void provider debt');
$check(!$voidPayout->evaluate('boolean(//section[contains(@class,"clinical-money-trail")]//article//dd[normalize-space()="70.00 ILS" and preceding-sibling::dt[normalize-space()="' . lang('UI.moneyTrailProviderRemaining') . '"]])'), 'Money trail provider card must not show raw voided debt');

// 7. Fully voided and fully refunded history must NOT claim collected payments preserved or show Paid on the page.
foreach (['void', 'refund'] as $reversalType) {
    $reversed = $parse(view('treatment/show', $makeInvoiceCase('0.00', '150.00', 'pending', [
        ['id' => 21, 'finance_id' => 91, 'type' => 'payment', 'amount' => '50.00'],
        ['id' => 22, 'finance_id' => 91, 'type' => $reversalType, 'amount' => '50.00'],
    ], ['paid' => 50.0, 'refunded' => 50.0])));
    $revReview = $reversed->evaluate('string(//aside/section[@aria-labelledby="treatment-review"])');
    $revTrail = $trailText($reversed);
    $check(str_contains($revReview, lang('ClinicalReview.paymentHistoryReview')), "Fully $reversalType should require Finance verification");
    $check(!str_contains($revReview, lang('ClinicalReview.paymentsPreserved')), "Fully $reversalType must not claim payments preserved");
    $check(!$hasPaidDt($reversed), "Fully $reversalType must not show Paid row in review panel");
    $check(!$hasPaidDt($reversed, '//section[contains(@class,"clinical-money-trail")]'), "Fully $reversalType must not show Paid in money trail");
    $check(str_contains($revTrail, lang('Finance.totalSettled')), "Fully $reversalType money trail should use totalSettled");
    $check(str_contains($revTrail, lang('Finance.refund') . ' / ' . lang('Finance.void')), "Fully $reversalType money trail should show refunded/voided stat");
}

// 8. Partial refund (amount_paid=70.00) must use recordedSettled + paymentHistoryReview without competing math.
$partialRefund = $parse(view('treatment/show', $makeInvoiceCase('70.00', '80.00', 'partial', [
    ['id' => 23, 'finance_id' => 91, 'type' => 'payment', 'amount' => '100.00'],
    ['id' => 24, 'finance_id' => 91, 'type' => 'refund', 'amount' => '30.00'],
], ['paid' => 100.0, 'refunded' => 30.0])));
$partialReview = $partialRefund->evaluate('string(//aside/section[@aria-labelledby="treatment-review"])');
$check(str_contains($partialReview, lang('ClinicalReview.recordedSettled')) && str_contains($partialReview, '70.00 ILS'), 'Partial refund should show server amount with settled label');
$check(str_contains($partialReview, lang('ClinicalReview.paymentHistoryReview')), 'Partial refund should advise verifying in Finance');
$check(!$hasPaidDt($partialRefund), 'Partial refund must not label amount_paid as Paid');
$check(!$hasPaidDt($partialRefund, '//section[contains(@class,"clinical-money-trail")]'), 'Partial refund money trail must not use Paid label');
$check(!str_contains($partialReview, lang('ClinicalReview.paymentsPreserved')), 'Partial refund must not claim payments preserved');

// 9. Mixed payment + adjustment must show both adjustmentRecorded and paymentHistoryReview.
$mixed = $parse(view('treatment/show', $makeInvoiceCase('150.00', '0.00', 'paid', [
    ['id' => 25, 'finance_id' => 91, 'type' => 'payment', 'amount' => '50.00'],
    ['id' => 26, 'finance_id' => 91, 'type' => 'adjustment', 'amount' => '100.00'],
])));
$mixedReview = $mixed->evaluate('string(//aside/section[@aria-labelledby="treatment-review"])');
$check(str_contains($mixedReview, lang('ClinicalReview.adjustmentRecorded')) && str_contains($mixedReview, lang('ClinicalReview.paymentHistoryReview')), 'Mixed payment+adjustment should show both notices');
$check(str_contains($mixedReview, lang('ClinicalReview.recordedSettled')) && !$hasPaidDt($mixed), 'Mixed payment+adjustment must not use Paid label');
$check(!$hasPaidDt($mixed, '//section[contains(@class,"clinical-money-trail")]'), 'Mixed payment+adjustment money trail must not use Paid label');

// 10. Legacy amount_paid without itemized payment_rows must not claim collected payments preserved.
$legacy = $parse(view('treatment/show', $makeInvoiceCase('80.00', '70.00', 'partial', [])));
$legacyReview = $legacy->evaluate('string(//aside/section[@aria-labelledby="treatment-review"])');
$check(str_contains($legacyReview, lang('ClinicalReview.legacyAmountReview')) && str_contains($legacyReview, lang('ClinicalReview.recordedSettled')), 'Legacy amount should use neutral review notice');
$check(!str_contains($legacyReview, lang('ClinicalReview.paymentsPreserved')) && !$hasPaidDt($legacy), 'Legacy amount must not claim collected payments');
$check(!$hasPaidDt($legacy, '//section[contains(@class,"clinical-money-trail")]'), 'Legacy money trail must not claim Paid');

// 11. Non-finance viewer must not see any of the new financial review labels, money trail, or amounts.
$permissionMode = 'history-view';
$hiddenWriteOff = $parse(view('treatment/show', $makeInvoiceCase('150.00', '0.00', 'paid', [
    ['id' => 20, 'finance_id' => 91, 'type' => 'adjustment', 'amount' => '150.00'],
])));
$hiddenReview = $hiddenWriteOff->evaluate('string(//aside/section[@aria-labelledby="treatment-review"])');
foreach (['recordedSettled', 'adjustmentRecorded', 'paymentHistoryReview', 'legacyAmountReview'] as $key) {
    $check(!str_contains($hiddenReview, lang('ClinicalReview.' . $key)), "Leaked ClinicalReview.$key to non-finance viewer");
}
$check(!$hiddenWriteOff->evaluate('boolean(//section[contains(@class,"clinical-money-trail")])'), 'Leaked money trail to non-finance viewer');
$check(!str_contains($hiddenReview, '150.00') && !str_contains($hiddenReview, 'INV-091'), 'Leaked money to non-finance viewer on write-off case');

$own = $parse(view('treatment/show', ['ownPrice'=>'347.25 ILS'] + $fullData));
$check($own->evaluate('count(//aside//bdi[@dir="ltr" and text()="347.25 ILS"])') === 1.0, 'Show one isolated agreed price');
$check(str_contains($own->evaluate('string(//aside)'), lang('Treatment.agreed_price')), 'Missing local price label');
$check(!$own->evaluate('boolean(//aside//a[contains(@href,"finance/")])'), 'Price must not grant billing actions');
$check(!str_contains($own->evaluate('string(//aside)'), 'INV-091'), 'Price must not include invoice history');

$permissionMode = 'all';
foreach (['150.00 ILS', '115.00 ILS'] as $price) {
    $cashier = $parse(view('treatment/show', ['ownPrice'=>$price] + $fullData));
    $aside = $cashier->evaluate('string(//aside)');
    $check(substr_count($aside, '150.00 ILS') === 1, 'Show the original amount only once');
    $check(str_contains($aside, lang('Treatment.original_charge')) === ($price !== '150.00 ILS'), 'Distinguish a corrected price');
    $check($cashier->evaluate('string(//aside//dt[text()="'.lang('Treatment.agreed_price').'"]/following-sibling::dd)') === $price,
        'Treating cashier needs the agreed price independent of invoice balance');
}

require_once APPPATH.'Services/InvoiceCorrectionMoney.php';
$open = ['charge_line'=>['id'=>3, 'status'=>'completed', 'currency'=>'ILS', 'net_production_amount'=>'150.00',
    'finance_id'=>null], 'charge_protected'=>false, 'money_trail'=>[], 'ownPrice'=>'150.00 ILS'] + $fullData;
foreach (['all', 'history-view'] as $permissionMode) {
    foreach ([false, true] as $enteredInError) {
        $page = $parse(view('treatment/show', compact('enteredInError') + $open));
        $aside = $page->evaluate('string(//aside)');
        $check(str_contains($aside, lang('Treatment.agreed_price')) === !$enteredInError, 'Current price only for valid work');
        if ($enteredInError) {
            $check(str_contains($aside, lang('Treatment.original_charge')) === ($permissionMode === 'all'), 'Authorized original only');
            $check(str_contains($aside, '150.00 ILS') === ($permissionMode === 'all'), 'No restricted historical price');
            $check(!str_contains($aside, lang('ClinicalReview.openChargeHint')), 'No editing hint on wrong-file charges');
            $check(!$page->evaluate('boolean(//a[contains(@href,"finance/create")])'), 'No invoice action for wrong-file work');
        }
    }
}

echo "$locale treatment cancellation impact review checks passed.\n";
