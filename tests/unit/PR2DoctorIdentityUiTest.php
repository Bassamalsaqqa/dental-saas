<?php

declare(strict_types=1);

namespace Tests\Unit;

use Tests\Support\MobileRender;
use App\Libraries\ProviderDisplayLabel;
use App\Services\ProviderDirectoryService;
use Tests\Support\PhaseBFixture;

/**
 * Validates distinct visible doctor identities and stable option values across
 * full create/edit/shared/global quick/patient drawer and dayboard column headers/actions.
 */
final class PR2DoctorIdentityUiTest extends PhaseBFixture
{
    private ProviderDirectoryService $directoryService;
    private array $bookingContext;
    private array $viewUserContext;

    protected function setUp(): void
    {
        MobileRender::checkTarget();
        parent::setUp();
        helper(['form', 'url', 'settings', 'auth', 'navigation', 'html']);
        $this->db->table('clinic_rooms')->insert([
            'clinic_id' => $this->clinic, 'name' => 'Synthetic room', 'is_active' => 1,
            'created_at' => '2026-01-01 09:00:00', 'updated_at' => '2026-01-01 09:00:00',
        ]);
        $this->directoryService = new ProviderDirectoryService($this->db);
        $this->bookingContext = $this->directoryService->getBookingContext($this->clinic);

        $clinicRow = $this->db->table('clinics')->where('id', $this->clinic)->get()->getRowArray() ?? [];
        $clinicRow['tagline'] = $clinicRow['tagline'] ?? 'Dental Care';
        $userRow = $this->db->table('users')->where('id', $this->actor)->get()->getRowArray() ?? [];

        $this->viewUserContext = [
            'clinic' => $clinicRow,
            'user' => (object) $userRow,
            'user_clinics' => [$clinicRow],
            'active_clinic_id' => $this->clinic,
            'current_clinic' => $clinicRow,
        ];
    }

    public function testProviderDisplayLabelPureFormatter(): void
    {
        $this->assertSame('#12', ProviderDisplayLabel::formatReference(12));
        $this->assertSame('', ProviderDisplayLabel::formatReference(0));
        $this->assertSame('', ProviderDisplayLabel::formatReference(null));

        $this->assertSame('#12 - Dr. Jane', ProviderDisplayLabel::forOption(12, 'Dr. Jane'));
        $this->assertSame('#12', ProviderDisplayLabel::forOption(12, ''));
        $this->assertSame('Dr. Jane', ProviderDisplayLabel::forOption(0, 'Dr. Jane'));

        $this->assertSame('#99 - Dr. Old (Currently Inactive)', ProviderDisplayLabel::forInactiveOption(99, 'Dr. Old', 'Currently Inactive'));
        $this->assertSame('Unassigned - Room A (Previously recorded chair)', ProviderDisplayLabel::forUnassignedOption('Room A', 'Previously recorded chair', 'Unassigned'));
        $this->assertSame('Unassigned (Previously recorded chair)', ProviderDisplayLabel::forUnassignedOption('', 'Previously recorded chair', 'Unassigned'));
    }

    public function testCreateViewRendersDistinctVisibleOptionTextsForDuplicateNamedDoctors(): void
    {
        foreach (['en', 'ar'] as $locale) {
            service('request')->setLocale($locale);
            \Config\Services::language()->setLocale($locale);

            $data = array_merge($this->viewUserContext, [
                'title' => 'New Appointment',
                'patients' => [],
                'validation' => \Config\Services::validation(),
                'loadSelect2' => true,
                'selected_patient' => null,
                'examination_id' => null,
                'clinical_procedure_id' => null,
                'appointment_type_prefill' => null,
                'chair_options' => ['Legacy room'],
                'booking_context' => $this->bookingContext,
                'requested_date' => '2026-11-09',
                'provider_id_prefill' => '',
                'return_to' => 'appointment',
            ]);

            $this->resetRenderer();
            $html = view('appointment/create', $data);
            MobileRender::save('create', $locale, $html, $this->providers);
            $doc = new \DOMDocument();
            @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
            $xpath = new \DOMXPath($doc);

            $options = $xpath->query('//select[@id="providerSelect"]/option[@value!=""]');
            $this->assertSame(4, $options->length, "Must render exactly 4 provider options in {$locale}");

            $texts = [];
            $values = [];
            foreach ($options as $option) {
                /** @var \DOMElement $option */
                $val = (int) $option->getAttribute('value');
                $txt = trim($option->textContent);
                $values[] = $val;
                $texts[] = $txt;

                $this->assertStringStartsWith('#' . $val . ' - ', $txt, "Option text must start with stable #ID in {$locale}");
                $this->assertStringContainsString('Duplicate Doctor', $txt);
            }

            // Numeric IDs unchanged and match synthetic fixtures
            $this->assertSame($this->providers, $values);
            // All visible option texts must be distinct despite duplicate doctor names
            $this->assertCount(4, array_unique($texts), "Option texts must be distinct for same-named doctors in {$locale}");

            // No first doctor autoselected when prefill is empty
            $selectedOptions = $xpath->query('//select[@id="providerSelect"]/option[@value!=""][@selected]');
            $this->assertSame(0, $selectedOptions->length, "No active doctor should be autoselected by default in {$locale}");

            // Prefill selection stability
            $prefillId = $this->providers[2];
            $data['provider_id_prefill'] = $prefillId;
            $this->resetRenderer();
            $htmlPrefilled = view('appointment/create', $data);
            $docPrefilled = new \DOMDocument();
            @$docPrefilled->loadHTML('<?xml encoding="UTF-8">' . $htmlPrefilled);
            $xpathPrefilled = new \DOMXPath($docPrefilled);

            $selectedPrefill = $xpathPrefilled->query('//select[@id="providerSelect"]/option[@selected]');
            $this->assertSame(1, $selectedPrefill->length);
            $this->assertSame((string) $prefillId, $selectedPrefill->item(0)->getAttribute('value'));
        }
    }

    public function testEditViewDistinguishesDuplicateDoctorsAndPreservesInactiveAndLegacyNull(): void
    {
        $patientRow = $this->db->table('patients')->where('id', $this->patient)->get()->getRowArray() ?? [];

        foreach (['en', 'ar'] as $locale) {
            service('request')->setLocale($locale);
            \Config\Services::language()->setLocale($locale);

            $appointmentRow = [
                'id' => 888,
                'appointment_id' => 'APT-888',
                'patient_id' => $this->patient,
                'first_name' => $patientRow['first_name'] ?? 'Synthetic',
                'last_name' => $patientRow['last_name'] ?? 'Patient',
                'appointment_date' => '2026-11-09',
                'appointment_time' => '10:00:00',
                'duration' => 30,
                'appointment_type' => 'consultation',
                'chair_name' => 'Historical Chair',
                'provider_user_id' => $this->providers[1],
                'status' => 'scheduled',
                'notes' => 'Synthetic test note',
            ];

            $data = array_merge($this->viewUserContext, [
                'title' => 'Edit Appointment',
                'appointment' => $appointmentRow,
                'patients' => [$patientRow],
                'validation' => \Config\Services::validation(),
                'loadSelect2' => true,
                'chair_options' => ['Legacy room'],
                'booking_context' => $this->bookingContext,
                'return_to' => 'appointment',
            ]);

            $this->resetRenderer();
            $html = view('appointment/edit', $data);
            MobileRender::save('edit', $locale, $html, $this->providers);
            $doc = new \DOMDocument();
            @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
            $xpath = new \DOMXPath($doc);

            // Active doctor choices
            $options = $xpath->query('//select[@id="providerSelect"]/option[@value!=""]');
            $this->assertSame(4, $options->length);

            $texts = [];
            foreach ($options as $opt) {
                $txt = trim($opt->textContent);
                $val = (int) $opt->getAttribute('value');
                $texts[] = $txt;
                $this->assertStringStartsWith('#' . $val . ' - ', $txt);
            }
            $this->assertCount(4, array_unique($texts));

            // Selected prefill must be the current provider
            $selected = $xpath->query('//select[@id="providerSelect"]/option[@selected]');
            $this->assertSame(1, $selected->length);
            $this->assertSame((string) $this->providers[1], $selected->item(0)->getAttribute('value'));

            // Test Inactive Current Doctor: retains stored snapshot + visible stable ID
            $inactiveAppointment = $appointmentRow;
            $inactiveAppointment['provider_user_id'] = 77777;
            $inactiveAppointment['chair_name'] = 'Dr. Inactive Specialist';
            $dataInactive = $data;
            $dataInactive['appointment'] = $inactiveAppointment;

            $this->resetRenderer();
            $htmlInactive = view('appointment/edit', $dataInactive);
            $docInactive = new \DOMDocument();
            @$docInactive->loadHTML('<?xml encoding="UTF-8">' . $htmlInactive);
            $xpathInactive = new \DOMXPath($docInactive);

            $inactiveOpt = $xpathInactive->query('//select[@id="providerSelect"]/option[@value="77777"]');
            $this->assertSame(1, $inactiveOpt->length, "Must render inactive doctor option with numeric ID");
            $this->assertTrue($inactiveOpt->item(0)->hasAttribute('selected'));
            $inactiveText = trim($inactiveOpt->item(0)->textContent);
            $this->assertStringStartsWith('#77777 - ', $inactiveText);
            $this->assertStringContainsString('Dr. Inactive Specialist', $inactiveText);

            // Test Legacy NULL: clearly unassigned, not fabricated (#0 or #null forbidden), retains snapshot
            $legacyNullAppointment = $appointmentRow;
            $legacyNullAppointment['provider_user_id'] = null;
            $legacyNullAppointment['chair_name'] = 'Historical Dental Unit 3';
            $dataLegacy = $data;
            $dataLegacy['appointment'] = $legacyNullAppointment;

            $this->resetRenderer();
            $htmlLegacy = view('appointment/edit', $dataLegacy);
            $docLegacy = new \DOMDocument();
            @$docLegacy->loadHTML('<?xml encoding="UTF-8">' . $htmlLegacy);
            $xpathLegacy = new \DOMXPath($docLegacy);

            $legacyOpt = $xpathLegacy->query('//select[@id="providerSelect"]/option[@value=""]');
            // Exactly one unassigned legacy option (no duplicate empty choices)
            $this->assertSame(1, $legacyOpt->length, "Must render exactly one unassigned legacy empty option in {$locale}");
            $onlyEmptyOpt = $legacyOpt->item(0);
            $onlyEmptyText = trim($onlyEmptyOpt->textContent);
            $this->assertTrue($onlyEmptyOpt->hasAttribute('selected'), "Legacy appointment must preselect unassigned legacy option in {$locale}");
            $this->assertStringContainsString('Historical Dental Unit 3', $onlyEmptyText);
            $this->assertStringContainsString(lang('DoctorScheduling.unassignedDoctor'), $onlyEmptyText);
            $this->assertStringContainsString(lang('DoctorScheduling.legacyStoredChairOption'), $onlyEmptyText);
            $this->assertStringNotContainsString('#', $onlyEmptyText, "Legacy NULL must not fabricate a numeric #ID");

            // No accidental doctor assignment
            $selectedAny = $xpathLegacy->query('//select[@id="providerSelect"]/option[@selected]');
            $this->assertSame(1, $selectedAny->length);
            $this->assertSame('', $selectedAny->item(0)->getAttribute('value'));
            $this->assertSame(0, $xpathLegacy->query('//select[@id="providerSelect"]/option[@value!=""][@selected]')->length);
        }
    }

    public function testSharedQuickModalAndPatientDrawerRenderDistinctOptions(): void
    {
        $patientRow = $this->db->table('patients')->where('id', $this->patient)->get()->getRowArray();

        foreach (['en', 'ar'] as $locale) {
            service('request')->setLocale($locale);
            \Config\Services::language()->setLocale($locale);

            // 1. Shared quick create modal
            $modalData = [
                'isRtl' => ($locale === 'ar'),
                'return_to' => 'appointment',
                'selected_patient' => $patientRow,
                'chair_options' => ['Legacy room'],
                'booking_context' => $this->bookingContext,
                'provider_id_prefill' => null,
                'requested_date' => '2026-11-09',
            ];

            $this->resetRenderer();
            $modalHtml = view('appointment/partials/quick_create_modal', $modalData);
            $docModal = new \DOMDocument();
            @$docModal->loadHTML('<?xml encoding="UTF-8">' . $modalHtml);
            $xpathModal = new \DOMXPath($docModal);

            $modalOptions = $xpathModal->query('//select[@name="provider_user_id"]/option[@value!=""]');
            $this->assertSame(4, $modalOptions->length);
            MobileRender::save('quick', $locale, $docModal->saveHTML($modalOptions->item(0)->parentNode), $this->providers);
            $modalTexts = [];
            foreach ($modalOptions as $opt) {
                $txt = trim($opt->textContent);
                $modalTexts[] = $txt;
                $this->assertStringStartsWith('#' . $opt->getAttribute('value') . ' - ', $txt);
            }
            $this->assertCount(4, array_unique($modalTexts));

            // 2. Global quick create modals
            $globalData = [
                'is_rtl' => ($locale === 'ar'),
                'chair_options' => ['Legacy room'],
                'booking_context' => $this->bookingContext,
                'requested_date' => '2026-11-09',
            ];
            $this->resetRenderer();
            $globalHtml = view('components/global_quick_create_modals', $globalData);
            $docGlobal = new \DOMDocument();
            @$docGlobal->loadHTML('<?xml encoding="UTF-8">' . $globalHtml);
            $xpathGlobal = new \DOMXPath($docGlobal);

            $globalOptions = $xpathGlobal->query('//select[@name="provider_user_id"]/option[@value!=""]');
            $this->assertSame(4, $globalOptions->length);
            $globalTexts = [];
            foreach ($globalOptions as $opt) {
                $txt = trim($opt->textContent);
                $globalTexts[] = $txt;
                $this->assertStringStartsWith('#' . $opt->getAttribute('value') . ' - ', $txt);
            }
            $this->assertCount(4, array_unique($globalTexts));

            // 3. Patient appointment drawer (form_fields)
            $drawerData = [
                'contextual' => true,
                'selected_patient' => $patientRow,
                'chair_options' => ['Legacy room'],
                'booking_context' => $this->bookingContext,
                'provider_id_prefill' => $this->providers[3],
                'requested_date' => '2026-11-09',
                'field_id_prefix' => 'patient_drawer_',
            ];
            $this->resetRenderer();
            $drawerHtml = view('appointment/partials/form_fields', $drawerData);
            $docDrawer = new \DOMDocument();
            @$docDrawer->loadHTML('<?xml encoding="UTF-8">' . $drawerHtml);
            $xpathDrawer = new \DOMXPath($docDrawer);

            $drawerOptions = $xpathDrawer->query('//select[@name="provider_user_id"]/option[@value!=""]');
            $this->assertSame(4, $drawerOptions->length);
            MobileRender::save('drawer', $locale, $docDrawer->saveHTML($drawerOptions->item(0)->parentNode), $this->providers);
            $selectedDrawer = $xpathDrawer->query('//select[@name="provider_user_id"]/option[@selected]');
            $this->assertSame(1, $selectedDrawer->length);
            $this->assertSame((string) $this->providers[3], $selectedDrawer->item(0)->getAttribute('value'));
        }
    }

    public function testDayboardHeaderAndActionsDisplayStableDoctorReference(): void
    {
        $rows = [];
        foreach ($this->providers as $i => $id) {
            $rows[] = [
                'id' => 300 + $i,
                'provider_user_id' => $id,
                'appointment_date' => '2026-11-09',
                'appointment_time' => '09:30:00',
                'duration' => 30,
                'status' => 'scheduled',
                'first_name' => 'Synthetic',
                'last_name' => 'Patient ' . $i,
            ];
        }

        // The historical column appears only when a visit lacks a roster match.
        $rows[] = array_replace($rows[0], ['id' => 400, 'provider_user_id' => null, 'last_name' => 'Legacy']);

        foreach (['en', 'ar'] as $locale) {
            service('request')->setLocale($locale);
            \Config\Services::language()->setLocale($locale);

            $this->resetRenderer();
            $assigned = view('appointment/partials/doctor_dayboard', [
                'booking_context' => $this->bookingContext,
                'appointments' => array_slice($rows, 0, -1),
                'selected_date' => '2026-11-09',
            ]);
            self::assertStringNotContainsString('data-dayboard-legacy-column="1"', $assigned);
            MobileRender::save('calendar', $locale, $assigned, $this->providers);
            $this->resetRenderer();
            $dayboardHtml = view('appointment/partials/doctor_dayboard', [
                'booking_context' => $this->bookingContext,
                'appointments' => $rows,
                'selected_date' => '2026-11-09',
            ]);
            $this->assertStringNotContainsString('DoctorScheduling.', $dayboardHtml);

            $doc = new \DOMDocument();
            @$doc->loadHTML('<?xml encoding="UTF-8">' . $dayboardHtml);
            $xpath = new \DOMXPath($doc);

            $legacyCol = $xpath->query('//section[contains(concat(" ", normalize-space(@class), " "), " doctor-dayboard-column ")][@data-dayboard-legacy-column="1"]');
            $this->assertSame(1, $legacyCol->length, "Legacy column must exist in {$locale}");

            foreach ($this->providers as $docId) {
                // Semantic <section class="doctor-dayboard-column"> exists for each doctor
                $col = $xpath->query('//section[contains(concat(" ", normalize-space(@class), " "), " doctor-dayboard-column ")][@data-provider-user-id="' . $docId . '"]');
                $this->assertSame(1, $col->length, "Column for doctor {$docId} must exist in {$locale}");

                // Column heading includes stable #ID prefix and doctor name
                $h3 = $xpath->query('.//header/h3', $col->item(0));
                $this->assertSame(1, $h3->length, "Doctor {$docId} column must have header h3 in {$locale}");
                $headingText = trim($h3->item(0)->textContent);
                $this->assertStringStartsWith('#' . $docId . ' - ', $headingText, "Heading must start with stable #ID in {$locale}");
                $this->assertStringContainsString('Duplicate Doctor', $headingText);

                // Visible Book action link targets the exact provider_user_id and selected date
                $bookBtn = $xpath->query('.//header/a[contains(@href, "provider_user_id=' . $docId . '")]', $col->item(0));
                $this->assertSame(1, $bookBtn->length, "Doctor {$docId} column must have booking link in {$locale}");
                $href = $bookBtn->item(0)->getAttribute('href');
                $this->assertStringContainsString('appointment/create', $href);
                $this->assertStringContainsString('appointment_date=2026-11-09', $href);
                $this->assertSame(trim((string) lang('DoctorScheduling.newBooking')), trim($bookBtn->item(0)->textContent));
            }
        }
    }
}
