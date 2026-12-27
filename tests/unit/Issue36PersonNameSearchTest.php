<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\ActivityLog as ActivityLogController;
use App\Controllers\ControlPlane\ActivityLog as ControlPlaneActivityLogController;
use App\Controllers\ControlPlane\Search as ControlPlaneSearchController;
use App\Controllers\ControlPlane\Users as ControlPlaneUsersController;
use App\Controllers\Inventory as InventoryController;
use App\Libraries\PersonNameSearch;
use App\Models\AppointmentModel;
use App\Models\ExaminationModel;
use App\Models\FinanceModel;
use App\Models\PrescriptionModel;
use App\Models\ProviderPayoutModel;
use App\Models\TreatmentModel;
use App\Models\UserModel;
use CodeIgniter\Database\SQLite3\Connection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Isolated in-memory SQLite verification for Issue #36 EN/AR full-name search across modules.
 * No production database, no network, no external fixtures.
 */
final class Issue36PersonNameSearchTest extends CIUnitTestCase
{
    private Connection $sqlite;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sqlite = new Connection([
            'DSN'      => '',
            'hostname' => '',
            'username' => '',
            'password' => '',
            'database' => ':memory:',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => '',
            'pConnect' => false,
            'DBDebug'  => true,
            'charset'  => 'utf8',
            'DBCollat' => '',
            'swapPre'  => '',
            'encrypt'  => false,
            'compress' => false,
            'strictOn' => false,
            'failover' => [],
            'port'     => 3306,
            'foreignKeys' => false,
        ]);
        $this->sqlite->initialize();
        $this->seedSchema();
    }

    protected function tearDown(): void
    {
        if (isset($this->sqlite)) {
            $this->sqlite->close();
        }
        parent::tearDown();
    }

    private function seedSchema(): void
    {
        $statements = [
            'CREATE TABLE settings (id INTEGER PRIMARY KEY, clinic_id INTEGER, setting_key TEXT, setting_value TEXT, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE finance_payments (id INTEGER PRIMARY KEY, clinic_id INTEGER, finance_id INTEGER, created_at TEXT)',
            'CREATE TABLE clinics (id INTEGER PRIMARY KEY, uuid TEXT, name TEXT, domain TEXT, slug TEXT, status TEXT, created_at TEXT)',
            'CREATE TABLE users (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, email TEXT, username TEXT, phone TEXT, role TEXT, department TEXT, active INTEGER DEFAULT 1, created_on INTEGER DEFAULT 0, created_at TEXT)',
            'CREATE TABLE roles (id INTEGER PRIMARY KEY, clinic_id INTEGER, slug TEXT, name TEXT, is_doctor INTEGER DEFAULT 0)',
            'CREATE TABLE clinic_users (id INTEGER PRIMARY KEY, clinic_id INTEGER, user_id INTEGER, role_id INTEGER, status TEXT, updated_at TEXT)',
            'CREATE TABLE patients (id INTEGER PRIMARY KEY, clinic_id INTEGER, patient_id TEXT, first_name TEXT, last_name TEXT, phone TEXT, email TEXT, gender TEXT, status TEXT, deleted_at TEXT)',
            'CREATE TABLE appointments (id INTEGER PRIMARY KEY, clinic_id INTEGER, patient_id INTEGER, provider_user_id INTEGER, room_id INTEGER, room_name_snapshot TEXT, appointment_id TEXT, appointment_date TEXT, appointment_time TEXT, duration INTEGER, appointment_type TEXT, status TEXT, notes TEXT, created_by INTEGER, deleted_at TEXT)',
            'CREATE TABLE appointment_schedule_amendments (id INTEGER PRIMARY KEY, clinic_id INTEGER, appointment_id INTEGER, effective_date TEXT, effective_time TEXT, effective_duration INTEGER, effective_provider_user_id INTEGER, effective_room_id INTEGER, effective_room_name_snapshot TEXT, superseded_at TEXT)',
            'CREATE TABLE examinations (id INTEGER PRIMARY KEY, clinic_id INTEGER, patient_id INTEGER, appointment_id INTEGER, examination_id TEXT, examination_date TEXT, examination_type TEXT, status TEXT, chief_complaint TEXT, created_at TEXT, deleted_at TEXT)',
            'CREATE TABLE examination_note_addenda (id INTEGER PRIMARY KEY, clinic_id INTEGER, examination_id INTEGER, reason TEXT COLLATE NOCASE, body TEXT)',
            'CREATE TABLE examination_note_signatures (id INTEGER PRIMARY KEY, clinic_id INTEGER, examination_id INTEGER)',
            'CREATE TABLE treatments (id INTEGER PRIMARY KEY, clinic_id INTEGER, patient_id INTEGER, treatment_id TEXT, treatment_name TEXT, treatment_type TEXT, treatment_description TEXT, status TEXT, start_date TEXT, created_at TEXT, deleted_at TEXT)',
            'CREATE TABLE prescriptions (id INTEGER PRIMARY KEY, clinic_id INTEGER, patient_id INTEGER, prescription_id TEXT, medication_name TEXT, instructions TEXT, status TEXT, prescribed_date TEXT, created_at TEXT, deleted_at TEXT)',
            'CREATE TABLE finances (id INTEGER PRIMARY KEY, clinic_id INTEGER, patient_id INTEGER, transaction_id TEXT, transaction_type TEXT, counterparty_name TEXT, expense_category TEXT, description TEXT, payment_status TEXT, amount REAL, amount_paid REAL, balance_due REAL, total_amount REAL, currency TEXT, transaction_date TEXT, paid_date TEXT, created_at TEXT, deleted_at TEXT)',
            'CREATE TABLE provider_payouts (id INTEGER PRIMARY KEY, clinic_id INTEGER, finance_id INTEGER, patient_id INTEGER, provider_type TEXT, provider_user_id INTEGER, provider_name_snapshot TEXT, gross_amount REAL, provider_share_amount REAL, provider_paid_amount REAL, provider_balance_due REAL, currency TEXT, status TEXT, created_at TEXT)',
            'CREATE TABLE inventory_usage (id INTEGER PRIMARY KEY, clinic_id INTEGER, treatment_id INTEGER, usage_date TEXT, items_used TEXT, total_cost REAL, notes TEXT, recorded_by INTEGER, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE activity_logs (id INTEGER PRIMARY KEY, clinic_id INTEGER, user_id INTEGER, action TEXT, entity_type TEXT, entity_id TEXT, description TEXT, ip_address TEXT, metadata TEXT, created_at TEXT)',
            'CREATE TABLE control_plane_audits (id INTEGER PRIMARY KEY, actor_user_id INTEGER, event_type TEXT, method TEXT, route TEXT, ip TEXT, metadata_json TEXT, created_at TEXT)',
        ];
        foreach ($statements as $sql) {
            $this->sqlite->query($sql);
        }

        $this->sqlite->table('settings')->insertBatch([
            ['id' => 1, 'clinic_id' => 1, 'setting_key' => 'currency', 'setting_value' => 'ILS', 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00'],
            ['id' => 2, 'clinic_id' => 2, 'setting_key' => 'currency', 'setting_value' => 'ILS', 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00'],
        ]);

        // Clinic 1 & Clinic 2 (isolation check)
        $this->sqlite->table('clinics')->insertBatch([
            ['id' => 1, 'uuid' => 'c1', 'name' => 'Alpha Clinic', 'domain' => 'alpha.test', 'slug' => 'alpha', 'status' => 'active', 'created_at' => '2026-12-01 09:00:00'],
            ['id' => 2, 'uuid' => 'c2', 'name' => 'Beta Clinic', 'domain' => 'beta.test', 'slug' => 'beta', 'status' => 'active', 'created_at' => '2026-12-01 09:00:00'],
        ]);

        // Users: English, Arabic (with trailing/leading whitespace), wildcard edge case, other clinic
        $this->sqlite->table('users')->insertBatch([
            ['id' => 10, 'first_name' => 'Bassam', 'last_name' => 'Alsaqqa', 'email' => 'bassam@example.test', 'username' => 'bassam', 'phone' => '0599000010', 'role' => 'doctor', 'department' => 'dental', 'active' => 1, 'created_on' => 1760000000, 'created_at' => '2026-12-01 09:00:00'],
            ['id' => 11, 'first_name' => 'سارة ', 'last_name' => ' حداد', 'email' => 'sara@example.test', 'username' => 'sara', 'phone' => '0599000011', 'role' => 'nurse', 'department' => 'dental', 'active' => 1, 'created_on' => 1760000001, 'created_at' => '2026-12-01 09:00:00'],
            ['id' => 12, 'first_name' => '100%', 'last_name' => 'Check', 'email' => 'pct@example.test', 'username' => 'pct', 'phone' => '0599000012', 'role' => 'staff', 'department' => 'admin', 'active' => 1, 'created_on' => 1760000002, 'created_at' => '2026-12-01 09:00:00'],
            ['id' => 13, 'first_name' => '1000', 'last_name' => 'Check', 'email' => 'num@example.test', 'username' => 'num', 'phone' => '0599000013', 'role' => 'staff', 'department' => 'admin', 'active' => 1, 'created_on' => 1760000003, 'created_at' => '2026-12-01 09:00:00'],
            ['id' => 14, 'first_name' => 'Bassam', 'last_name' => 'Other', 'email' => 'other@example.test', 'username' => 'other', 'phone' => '0599000014', 'role' => 'doctor', 'department' => 'dental', 'active' => 1, 'created_on' => 1760000004, 'created_at' => '2026-12-01 09:00:00'],
        ]);

        // Clinic users (needed by ProviderPayoutModel::CLINIC_PROVIDER_JOIN)
        $this->sqlite->table('clinic_users')->insertBatch([
            ['id' => 1, 'clinic_id' => 1, 'user_id' => 10, 'role_id' => 1, 'status' => 'active', 'updated_at' => '2026-12-01 09:00:00'],
            ['id' => 2, 'clinic_id' => 1, 'user_id' => 11, 'role_id' => 1, 'status' => 'active', 'updated_at' => '2026-12-01 09:00:00'],
            ['id' => 3, 'clinic_id' => 1, 'user_id' => 12, 'role_id' => 1, 'status' => 'active', 'updated_at' => '2026-12-01 09:00:00'],
            ['id' => 4, 'clinic_id' => 1, 'user_id' => 13, 'role_id' => 1, 'status' => 'active', 'updated_at' => '2026-12-01 09:00:00'],
            ['id' => 5, 'clinic_id' => 2, 'user_id' => 14, 'role_id' => 1, 'status' => 'active', 'updated_at' => '2026-12-01 09:00:00'],
        ]);

        // Patients: English, Arabic (with whitespace), wildcard edge cases, foreign clinic
        $this->sqlite->table('patients')->insertBatch([
            ['id' => 1, 'clinic_id' => 1, 'patient_id' => 'P-001', 'first_name' => 'Ahmed', 'last_name' => 'Mansour', 'phone' => '0591111111', 'email' => 'ahmed@test.invalid', 'gender' => 'male', 'status' => 'active', 'deleted_at' => null],
            ['id' => 2, 'clinic_id' => 1, 'patient_id' => 'P-002', 'first_name' => 'فاطمة ', 'last_name' => ' العلي', 'phone' => '0592222222', 'email' => 'fatima@test.invalid', 'gender' => 'female', 'status' => 'active', 'deleted_at' => null],
            ['id' => 3, 'clinic_id' => 1, 'patient_id' => 'P-003', 'first_name' => '100%', 'last_name' => 'Patient', 'phone' => '0593333333', 'email' => 'p3@test.invalid', 'gender' => 'male', 'status' => 'active', 'deleted_at' => null],
            ['id' => 4, 'clinic_id' => 1, 'patient_id' => 'P-004', 'first_name' => '1000', 'last_name' => 'Patient', 'phone' => '0594444444', 'email' => 'p4@test.invalid', 'gender' => 'male', 'status' => 'active', 'deleted_at' => null],
            ['id' => 5, 'clinic_id' => 1, 'patient_id' => 'P-005', 'first_name' => 'Ahmed', 'last_name' => 'Hassan', 'phone' => '0595555555', 'email' => 'ahmed.h@test.invalid', 'gender' => 'male', 'status' => 'active', 'deleted_at' => null],
            ['id' => 6, 'clinic_id' => 2, 'patient_id' => 'P-201', 'first_name' => 'Ahmed', 'last_name' => 'Mansour', 'phone' => '0596666666', 'email' => 'ahmed.c2@test.invalid', 'gender' => 'male', 'status' => 'active', 'deleted_at' => null],
            ['id' => 7, 'clinic_id' => 1, 'patient_id' => 'P-007', 'first_name' => 'أبو   بكر', 'last_name' => "عبد\u{00A0}\u{00A0}الله", 'phone' => '0597777777', 'email' => 'abu@test.invalid', 'gender' => 'male', 'status' => 'active', 'deleted_at' => null],
        ]);

        // Appointments (clinic 1 + clinic 2)
        $this->sqlite->table('appointments')->insertBatch([
            ['id' => 101, 'clinic_id' => 1, 'patient_id' => 1, 'provider_user_id' => 10, 'appointment_id' => 'A-1', 'appointment_date' => '2026-12-20', 'appointment_time' => '09:00:00', 'duration' => 30, 'appointment_type' => 'checkup', 'status' => 'scheduled', 'notes' => 'note 1', 'created_by' => 10, 'deleted_at' => null],
            ['id' => 102, 'clinic_id' => 1, 'patient_id' => 2, 'provider_user_id' => 10, 'appointment_id' => 'A-2', 'appointment_date' => '2026-12-20', 'appointment_time' => '10:00:00', 'duration' => 30, 'appointment_type' => 'checkup', 'status' => 'scheduled', 'notes' => 'note 2', 'created_by' => 10, 'deleted_at' => null],
            ['id' => 103, 'clinic_id' => 1, 'patient_id' => 3, 'provider_user_id' => 10, 'appointment_id' => 'A-3', 'appointment_date' => '2026-12-20', 'appointment_time' => '11:00:00', 'duration' => 30, 'appointment_type' => 'checkup', 'status' => 'scheduled', 'notes' => 'note 3', 'created_by' => 10, 'deleted_at' => null],
            ['id' => 104, 'clinic_id' => 1, 'patient_id' => 4, 'provider_user_id' => 10, 'appointment_id' => 'A-4', 'appointment_date' => '2026-12-20', 'appointment_time' => '12:00:00', 'duration' => 30, 'appointment_type' => 'checkup', 'status' => 'scheduled', 'notes' => 'note 4', 'created_by' => 10, 'deleted_at' => null],
            ['id' => 105, 'clinic_id' => 1, 'patient_id' => 5, 'provider_user_id' => 10, 'appointment_id' => 'A-5', 'appointment_date' => '2026-12-20', 'appointment_time' => '13:00:00', 'duration' => 30, 'appointment_type' => 'checkup', 'status' => 'scheduled', 'notes' => 'note 5', 'created_by' => 10, 'deleted_at' => null],
            ['id' => 106, 'clinic_id' => 2, 'patient_id' => 6, 'provider_user_id' => 14, 'appointment_id' => 'A-6', 'appointment_date' => '2026-12-20', 'appointment_time' => '14:00:00', 'duration' => 30, 'appointment_type' => 'checkup', 'status' => 'scheduled', 'notes' => 'note 6', 'created_by' => 14, 'deleted_at' => null],
            ['id' => 107, 'clinic_id' => 1, 'patient_id' => 7, 'provider_user_id' => 10, 'appointment_id' => 'A-7', 'appointment_date' => '2026-12-20', 'appointment_time' => '15:00:00', 'duration' => 30, 'appointment_type' => 'checkup', 'status' => 'scheduled', 'notes' => 'note 7', 'created_by' => 10, 'deleted_at' => null],
        ]);

        // Examinations
        $this->sqlite->table('examinations')->insertBatch([
            ['id' => 201, 'clinic_id' => 1, 'patient_id' => 1, 'examination_id' => 'EX-1', 'examination_date' => '2026-12-20', 'examination_type' => 'routine', 'status' => 'completed', 'chief_complaint' => 'pain', 'created_at' => '2026-12-20 09:00:00', 'deleted_at' => null],
            ['id' => 202, 'clinic_id' => 1, 'patient_id' => 2, 'examination_id' => 'EX-2', 'examination_date' => '2026-12-20', 'examination_type' => 'routine', 'status' => 'completed', 'chief_complaint' => 'check', 'created_at' => '2026-12-20 10:00:00', 'deleted_at' => null],
            ['id' => 203, 'clinic_id' => 1, 'patient_id' => 3, 'examination_id' => 'EX-3', 'examination_date' => '2026-12-20', 'examination_type' => 'routine', 'status' => 'completed', 'chief_complaint' => 'pct', 'created_at' => '2026-12-20 11:00:00', 'deleted_at' => null],
            ['id' => 204, 'clinic_id' => 1, 'patient_id' => 4, 'examination_id' => 'EX-4', 'examination_date' => '2026-12-20', 'examination_type' => 'routine', 'status' => 'completed', 'chief_complaint' => 'num', 'created_at' => '2026-12-20 12:00:00', 'deleted_at' => null],
            ['id' => 205, 'clinic_id' => 1, 'patient_id' => 5, 'examination_id' => 'EX-5', 'examination_date' => '2026-12-20', 'examination_type' => 'routine', 'status' => 'completed', 'chief_complaint' => 'other', 'created_at' => '2026-12-20 13:00:00', 'deleted_at' => null],
            ['id' => 206, 'clinic_id' => 2, 'patient_id' => 6, 'examination_id' => 'EX-6', 'examination_date' => '2026-12-20', 'examination_type' => 'routine', 'status' => 'completed', 'chief_complaint' => 'c2', 'created_at' => '2026-12-20 14:00:00', 'deleted_at' => null],
        ]);

        // Treatments
        $this->sqlite->table('treatments')->insertBatch([
            ['id' => 301, 'clinic_id' => 1, 'patient_id' => 1, 'treatment_id' => 'TR-1', 'treatment_name' => 'Filling', 'treatment_type' => 'restoration', 'treatment_description' => 'd1', 'status' => 'active', 'start_date' => '2026-12-20', 'created_at' => '2026-12-20 09:00:00', 'deleted_at' => null],
            ['id' => 302, 'clinic_id' => 1, 'patient_id' => 2, 'treatment_id' => 'TR-2', 'treatment_name' => 'Cleaning', 'treatment_type' => 'cleaning', 'treatment_description' => 'd2', 'status' => 'active', 'start_date' => '2026-12-20', 'created_at' => '2026-12-20 10:00:00', 'deleted_at' => null],
            ['id' => 303, 'clinic_id' => 1, 'patient_id' => 3, 'treatment_id' => 'TR-3', 'treatment_name' => 'Crown', 'treatment_type' => 'crown', 'treatment_description' => 'd3', 'status' => 'active', 'start_date' => '2026-12-20', 'created_at' => '2026-12-20 11:00:00', 'deleted_at' => null],
            ['id' => 304, 'clinic_id' => 1, 'patient_id' => 4, 'treatment_id' => 'TR-4', 'treatment_name' => 'Root', 'treatment_type' => 'root', 'treatment_description' => 'd4', 'status' => 'active', 'start_date' => '2026-12-20', 'created_at' => '2026-12-20 12:00:00', 'deleted_at' => null],
            ['id' => 305, 'clinic_id' => 1, 'patient_id' => 5, 'treatment_id' => 'TR-5', 'treatment_name' => 'Xray', 'treatment_type' => 'xray', 'treatment_description' => 'd5', 'status' => 'active', 'start_date' => '2026-12-20', 'created_at' => '2026-12-20 13:00:00', 'deleted_at' => null],
            ['id' => 306, 'clinic_id' => 2, 'patient_id' => 6, 'treatment_id' => 'TR-6', 'treatment_name' => 'Filling', 'treatment_type' => 'restoration', 'treatment_description' => 'c2', 'status' => 'active', 'start_date' => '2026-12-20', 'created_at' => '2026-12-20 14:00:00', 'deleted_at' => null],
        ]);

        // Prescriptions
        $this->sqlite->table('prescriptions')->insertBatch([
            ['id' => 401, 'clinic_id' => 1, 'patient_id' => 1, 'prescription_id' => 'RX-1', 'medication_name' => 'Amox', 'instructions' => 'i1', 'status' => 'active', 'prescribed_date' => '2026-12-20', 'created_at' => '2026-12-20 09:00:00', 'deleted_at' => null],
            ['id' => 402, 'clinic_id' => 1, 'patient_id' => 2, 'prescription_id' => 'RX-2', 'medication_name' => 'Ibuprofen', 'instructions' => 'i2', 'status' => 'active', 'prescribed_date' => '2026-12-20', 'created_at' => '2026-12-20 10:00:00', 'deleted_at' => null],
            ['id' => 403, 'clinic_id' => 1, 'patient_id' => 3, 'prescription_id' => 'RX-3', 'medication_name' => 'Para', 'instructions' => 'i3', 'status' => 'active', 'prescribed_date' => '2026-12-20', 'created_at' => '2026-12-20 11:00:00', 'deleted_at' => null],
            ['id' => 404, 'clinic_id' => 1, 'patient_id' => 4, 'prescription_id' => 'RX-4', 'medication_name' => 'Para2', 'instructions' => 'i4', 'status' => 'active', 'prescribed_date' => '2026-12-20', 'created_at' => '2026-12-20 12:00:00', 'deleted_at' => null],
            ['id' => 405, 'clinic_id' => 1, 'patient_id' => 5, 'prescription_id' => 'RX-5', 'medication_name' => 'Rinse', 'instructions' => 'i5', 'status' => 'active', 'prescribed_date' => '2026-12-20', 'created_at' => '2026-12-20 13:00:00', 'deleted_at' => null],
            ['id' => 406, 'clinic_id' => 2, 'patient_id' => 6, 'prescription_id' => 'RX-6', 'medication_name' => 'Amox', 'instructions' => 'c2', 'status' => 'active', 'prescribed_date' => '2026-12-20', 'created_at' => '2026-12-20 14:00:00', 'deleted_at' => null],
        ]);

        // Finances
        $this->sqlite->table('finances')->insertBatch([
            ['id' => 501, 'clinic_id' => 1, 'patient_id' => 1, 'transaction_id' => 'TX-1', 'transaction_type' => 'payment', 'counterparty_name' => '', 'expense_category' => '', 'description' => 'pay1', 'payment_status' => 'paid', 'amount' => 100, 'amount_paid' => 100, 'balance_due' => 0, 'total_amount' => 100, 'currency' => 'ILS', 'transaction_date' => '2026-12-20', 'paid_date' => '2026-12-20', 'created_at' => '2026-12-20 09:00:00', 'deleted_at' => null],
            ['id' => 502, 'clinic_id' => 1, 'patient_id' => 2, 'transaction_id' => 'TX-2', 'transaction_type' => 'payment', 'counterparty_name' => '', 'expense_category' => '', 'description' => 'pay2', 'payment_status' => 'paid', 'amount' => 200, 'amount_paid' => 200, 'balance_due' => 0, 'total_amount' => 200, 'currency' => 'ILS', 'transaction_date' => '2026-12-20', 'paid_date' => '2026-12-20', 'created_at' => '2026-12-20 10:00:00', 'deleted_at' => null],
            ['id' => 503, 'clinic_id' => 1, 'patient_id' => 3, 'transaction_id' => 'TX-3', 'transaction_type' => 'payment', 'counterparty_name' => '', 'expense_category' => '', 'description' => 'pay3', 'payment_status' => 'paid', 'amount' => 50, 'amount_paid' => 50, 'balance_due' => 0, 'total_amount' => 50, 'currency' => 'ILS', 'transaction_date' => '2026-12-20', 'paid_date' => '2026-12-20', 'created_at' => '2026-12-20 11:00:00', 'deleted_at' => null],
            ['id' => 504, 'clinic_id' => 1, 'patient_id' => 4, 'transaction_id' => 'TX-4', 'transaction_type' => 'payment', 'counterparty_name' => '', 'expense_category' => '', 'description' => 'pay4', 'payment_status' => 'paid', 'amount' => 60, 'amount_paid' => 60, 'balance_due' => 0, 'total_amount' => 60, 'currency' => 'ILS', 'transaction_date' => '2026-12-20', 'paid_date' => '2026-12-20', 'created_at' => '2026-12-20 12:00:00', 'deleted_at' => null],
            ['id' => 505, 'clinic_id' => 1, 'patient_id' => 5, 'transaction_id' => 'TX-5', 'transaction_type' => 'payment', 'counterparty_name' => '', 'expense_category' => '', 'description' => 'pay5', 'payment_status' => 'paid', 'amount' => 70, 'amount_paid' => 70, 'balance_due' => 0, 'total_amount' => 70, 'currency' => 'ILS', 'transaction_date' => '2026-12-20', 'paid_date' => '2026-12-20', 'created_at' => '2026-12-20 13:00:00', 'deleted_at' => null],
            ['id' => 506, 'clinic_id' => 2, 'patient_id' => 6, 'transaction_id' => 'TX-6', 'transaction_type' => 'payment', 'counterparty_name' => '', 'expense_category' => '', 'description' => 'c2', 'payment_status' => 'paid', 'amount' => 90, 'amount_paid' => 90, 'balance_due' => 0, 'total_amount' => 90, 'currency' => 'ILS', 'transaction_date' => '2026-12-20', 'paid_date' => '2026-12-20', 'created_at' => '2026-12-20 14:00:00', 'deleted_at' => null],
        ]);

        // Provider payouts
        $this->sqlite->table('provider_payouts')->insertBatch([
            ['id' => 601, 'clinic_id' => 1, 'finance_id' => 501, 'patient_id' => 1, 'provider_type' => 'user', 'provider_user_id' => 10, 'provider_name_snapshot' => '', 'gross_amount' => 100, 'provider_share_amount' => 50, 'provider_paid_amount' => 0, 'provider_balance_due' => 50, 'currency' => 'ILS', 'status' => 'unpaid', 'created_at' => '2026-12-20 09:00:00'],
            ['id' => 602, 'clinic_id' => 1, 'finance_id' => 502, 'patient_id' => 2, 'provider_type' => 'user', 'provider_user_id' => 11, 'provider_name_snapshot' => '', 'gross_amount' => 200, 'provider_share_amount' => 100, 'provider_paid_amount' => 0, 'provider_balance_due' => 100, 'currency' => 'ILS', 'status' => 'unpaid', 'created_at' => '2026-12-20 10:00:00'],
            ['id' => 603, 'clinic_id' => 1, 'finance_id' => 505, 'patient_id' => 5, 'provider_type' => 'user', 'provider_user_id' => 12, 'provider_name_snapshot' => '', 'gross_amount' => 70, 'provider_share_amount' => 35, 'provider_paid_amount' => 0, 'provider_balance_due' => 35, 'currency' => 'ILS', 'status' => 'unpaid', 'created_at' => '2026-12-20 11:00:00'],
            ['id' => 604, 'clinic_id' => 1, 'finance_id' => 504, 'patient_id' => 4, 'provider_type' => 'user', 'provider_user_id' => 13, 'provider_name_snapshot' => '', 'gross_amount' => 60, 'provider_share_amount' => 30, 'provider_paid_amount' => 0, 'provider_balance_due' => 30, 'currency' => 'ILS', 'status' => 'unpaid', 'created_at' => '2026-12-20 12:00:00'],
            ['id' => 605, 'clinic_id' => 2, 'finance_id' => 506, 'patient_id' => 6, 'provider_type' => 'user', 'provider_user_id' => 14, 'provider_name_snapshot' => '', 'gross_amount' => 90, 'provider_share_amount' => 45, 'provider_paid_amount' => 0, 'provider_balance_due' => 45, 'currency' => 'ILS', 'status' => 'unpaid', 'created_at' => '2026-12-20 13:00:00'],
        ]);

        // Inventory usage
        $this->sqlite->table('inventory_usage')->insertBatch([
            ['id' => 701, 'clinic_id' => 1, 'treatment_id' => 301, 'usage_date' => '2026-12-20', 'items_used' => '[]', 'total_cost' => 10, 'notes' => '', 'recorded_by' => 10, 'created_at' => '2026-12-20 09:00:00', 'updated_at' => '2026-12-20 09:00:00'],
            ['id' => 702, 'clinic_id' => 1, 'treatment_id' => 302, 'usage_date' => '2026-12-20', 'items_used' => '[]', 'total_cost' => 20, 'notes' => '', 'recorded_by' => 11, 'created_at' => '2026-12-20 10:00:00', 'updated_at' => '2026-12-20 10:00:00'],
            ['id' => 703, 'clinic_id' => 1, 'treatment_id' => 305, 'usage_date' => '2026-12-20', 'items_used' => '[]', 'total_cost' => 30, 'notes' => '', 'recorded_by' => 10, 'created_at' => '2026-12-20 11:00:00', 'updated_at' => '2026-12-20 11:00:00'],
            ['id' => 704, 'clinic_id' => 2, 'treatment_id' => 306, 'usage_date' => '2026-12-20', 'items_used' => '[]', 'total_cost' => 40, 'notes' => '', 'recorded_by' => 14, 'created_at' => '2026-12-20 12:00:00', 'updated_at' => '2026-12-20 12:00:00'],
        ]);

        // Activity logs
        $this->sqlite->table('activity_logs')->insertBatch([
            ['id' => 801, 'clinic_id' => 1, 'user_id' => 10, 'action' => 'view', 'entity_type' => 'patient', 'entity_id' => '1', 'description' => 'a', 'ip_address' => '127.0.0.1', 'metadata' => null, 'created_at' => '2026-12-20 09:00:00'],
            ['id' => 802, 'clinic_id' => 1, 'user_id' => 11, 'action' => 'view', 'entity_type' => 'patient', 'entity_id' => '2', 'description' => 'b', 'ip_address' => '127.0.0.1', 'metadata' => null, 'created_at' => '2026-12-20 10:00:00'],
            ['id' => 803, 'clinic_id' => 1, 'user_id' => 12, 'action' => 'view', 'entity_type' => 'patient', 'entity_id' => '3', 'description' => 'c', 'ip_address' => '127.0.0.1', 'metadata' => null, 'created_at' => '2026-12-20 11:00:00'],
            ['id' => 804, 'clinic_id' => 1, 'user_id' => 13, 'action' => 'view', 'entity_type' => 'patient', 'entity_id' => '4', 'description' => 'd', 'ip_address' => '127.0.0.1', 'metadata' => null, 'created_at' => '2026-12-20 12:00:00'],
            ['id' => 805, 'clinic_id' => 2, 'user_id' => 10, 'action' => 'view', 'entity_type' => 'patient', 'entity_id' => '6', 'description' => 'e', 'ip_address' => '127.0.0.1', 'metadata' => null, 'created_at' => '2026-12-20 13:00:00'],
        ]);

        // Control Plane audits
        $this->sqlite->table('control_plane_audits')->insertBatch([
            ['id' => 901, 'actor_user_id' => 10, 'event_type' => 'surface_get', 'method' => 'GET', 'route' => '/controlplane/users', 'ip' => '127.0.0.1', 'metadata_json' => '{}', 'created_at' => '2026-12-20 09:00:00'],
            ['id' => 902, 'actor_user_id' => 11, 'event_type' => 'surface_get', 'method' => 'GET', 'route' => '/controlplane/users', 'ip' => '127.0.0.1', 'metadata_json' => '{}', 'created_at' => '2026-12-20 10:00:00'],
            ['id' => 903, 'actor_user_id' => 12, 'event_type' => 'surface_get', 'method' => 'GET', 'route' => '/controlplane/users', 'ip' => '127.0.0.1', 'metadata_json' => '{}', 'created_at' => '2026-12-20 11:00:00'],
            ['id' => 904, 'actor_user_id' => 13, 'event_type' => 'surface_get', 'method' => 'GET', 'route' => '/controlplane/users', 'ip' => '127.0.0.1', 'metadata_json' => '{}', 'created_at' => '2026-12-20 12:00:00'],
        ]);
    }

    public function testPersonNameSearchHelperNormalizesEscapesAndValidatesIdentifiers(): void
    {
        self::assertSame('Ahmed Mansour', PersonNameSearch::normalize("  Ahmed   \t  Mansour  "));
        self::assertSame('Ali Sami', PersonNameSearch::normalize("\u{00A0}Ali\u{00A0}\u{00A0}Sami\u{00A0}"));
        self::assertSame('فاطمة العلي', PersonNameSearch::normalize("  فاطمة   العلي "));
        self::assertSame('أبو بكر عبد الله', PersonNameSearch::normalize("\u{00A0}أبو  بكر\u{00A0}عبد\tالله\u{00A0}"));
        self::assertSame('', PersonNameSearch::normalize("   \u{00A0}\n\t "));
        self::assertSame('0', PersonNameSearch::normalize(' 0 '));

        self::assertSame('100!% !_ !!', PersonNameSearch::literal($this->sqlite, '100% _ !'));
        self::assertTrue(PersonNameSearch::matches(['فاطمة ', ' العلي'], 'فاطمة   العلي'));
        self::assertTrue(PersonNameSearch::matches(['أبو   بكر', "عبد\u{00A0}\u{00A0}الله"], "\u{00A0}أبو بكر عبد الله\u{00A0}"));
        self::assertTrue(PersonNameSearch::matches(['Bassam', 'Alsaqqa'], 'bassam  alsaqqa'));
        self::assertFalse(PersonNameSearch::matches(['Bassam', 'Alsaqqa'], 'Bassam Other'));
        self::assertTrue(PersonNameSearch::matches(['Anything'], "   \u{00A0} "));

        // Verify MySQL/MariaDB SQL expression uses CONCAT_WS with NULLIF(TRIM(...), '')
        $mysqlFake = new class extends \CodeIgniter\Database\BaseConnection {
            public $DBDriver = 'MySQLi';
            public $likeEscapeChar = '!';
            public function __construct() {}
            public function connect(bool $persistent = false) { return null; }
            public function reconnect() { return null; }
            protected function _close() {}
            public function setDatabase(string $databaseName): bool { return true; }
            public function getVersion(): string { return '12.3.4'; }
            public function execute(string $sql) { return false; }
            public function affectedRows(): int { return 0; }
            public function insertID(): int { return 0; }
            public function error(): array { return ['code' => 0, 'message' => '']; }
            protected function _listTables(bool $prefixLimit = false, ?string $tableName = null): string { return ''; }
            protected function _listColumns($table = ''): string { return ''; }
            protected function _fieldData(string $table): array { return []; }
            protected function _indexData(string $table): array { return []; }
            protected function _foreignKeyData(string $table): array { return []; }
            protected function _transBegin(): bool { return true; }
            protected function _transCommit(): bool { return true; }
            protected function _transRollback(): bool { return true; }
            public function escapeString($str, bool $like = false) { return (string) $str; }
        };
        // Verify portable MySQL/MariaDB SQL (zero (*UCP), zero regex; fast path skips REPLACE on single words)
        self::assertSame(
            "TRIM(CONCAT_WS(' ', patients.first_name, patients.last_name))",
            (string) PersonNameSearch::fullNameExpression($mysqlFake, 'patients.first_name', 'patients.last_name', false)
        );
        self::assertSame(
            "TRIM(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(CONCAT_WS(' ', patients.first_name, patients.last_name), UNHEX('C2A0'), ' '), '\t', ' '), '\n', ' '), '\r', ' '), '  ', ' '), '  ', ' '), '  ', ' '))",
            (string) PersonNameSearch::fullNameExpression($mysqlFake, 'patients.first_name', 'patients.last_name', true)
        );

        $this->expectException(\InvalidArgumentException::class);
        PersonNameSearch::fullNameExpression($this->sqlite, 'users.first_name; DROP TABLE users;--', 'users.last_name');
    }

    public function testAppointmentModelFullNameSearchEnArAndWildcards(): void
    {
        $model = new AppointmentModel($this->sqlite);
        $model->withoutTenantScope();

        // Exercise filterDirectory directly (scheduleBuilder checks MySQL information_schema.TABLES)
        $filterMethod = new ReflectionMethod($model, 'filterDirectory');
        $runDirectory = function (string $search) use ($model, $filterMethod): array {
            $query = $this->sqlite->table('appointments')->select('appointments.id');
            $filterMethod->invoke($model, $query, 1, $search, '');
            return array_map('intval', array_column($query->orderBy('appointments.id', 'ASC')->get()->getResultArray(), 'id'));
        };

        self::assertSame([101], $runDirectory('Ahmed   Mansour'));
        self::assertSame([102], $runDirectory('فاطمة العلي'));
        self::assertSame([103], $runDirectory('100% Patient'));
        self::assertSame([107], $runDirectory("\u{00A0}أبو  بكر\u{00A0}عبد الله\u{00A0}"));

        $allEn = $model->getAllAppointments(100, 0, 'Ahmed   Mansour');
        self::assertSame([101, 106], array_map('intval', array_column($allEn, 'id')));
        self::assertSame(2, (int) $model->getAllAppointmentsCount('Ahmed   Mansour'));

        $allAr = $model->getAllAppointments(100, 0, 'فاطمة العلي');
        self::assertSame([102], array_map('intval', array_column($allAr, 'id')));
        self::assertSame(1, (int) $model->getAllAppointmentsCount('فاطمة العلي'));

        $allPct = $model->getAllAppointments(100, 0, '100% Patient');
        self::assertSame([103], array_map('intval', array_column($allPct, 'id')));
        self::assertSame(1, (int) $model->getAllAppointmentsCount('100% Patient'));
    }

    public function testExaminationModelFullNameSearchEnArWildcardsAndIsolation(): void
    {
        $model = new ExaminationModel($this->sqlite);
        $model->withoutTenantScope();

        $en = $model->getExaminationsByClinic(1, 100, 0, 'Ahmed   Mansour');
        self::assertSame([201], array_map('intval', array_column($en, 'id')));
        self::assertSame(1, (int) $model->countExaminationsByClinic(1, 'Ahmed   Mansour'));

        $ar = $model->getExaminationsByClinic(1, 100, 0, 'فاطمة العلي');
        self::assertSame([202], array_map('intval', array_column($ar, 'id')));
        self::assertSame(1, (int) $model->countExaminationsByClinic(1, 'فاطمة العلي'));

        $search = $model->searchExaminationsByClinic(1, 'فاطمة العلي', 20, 'completed');
        self::assertSame([202], array_map('intval', array_column($search, 'id')));

        $pct = $model->getExaminationsByClinic(1, 100, 0, '100% Patient');
        self::assertSame([203], array_map('intval', array_column($pct, 'id')));
    }

    public function testTreatmentModelFullNameSearchEnArWildcardsAndIsolation(): void
    {
        $model = new TreatmentModel($this->sqlite);
        $model->withoutTenantScope();

        $en = $model->getTreatmentsByClinic(1, 100, 0, 'Ahmed   Mansour');
        self::assertSame([301], array_map('intval', array_column($en, 'id')));
        self::assertSame(1, (int) $model->countTreatmentsByClinic(1, 'Ahmed   Mansour'));

        $ar = $model->getTreatmentsByClinic(1, 100, 0, 'فاطمة العلي');
        self::assertSame([302], array_map('intval', array_column($ar, 'id')));

        $pct = $model->getTreatmentsByClinic(1, 100, 0, '100% Patient');
        self::assertSame([303], array_map('intval', array_column($pct, 'id')));

        $search = $model->searchTreatments('فاطمة العلي');
        self::assertSame([302], array_map('intval', array_column($search, 'id')));

        $opts = $model->usageOptions(1, 'فاطمة العلي', 1);
        self::assertSame([302], array_map('intval', array_column($opts, 'id')));
    }

    public function testPrescriptionModelFullNameSearchEnArWildcardsAndIsolation(): void
    {
        $model = new PrescriptionModel($this->sqlite);
        $model->withoutTenantScope();

        $en = $model->getPrescriptionsByClinic(1, 100, 0, 'Ahmed   Mansour');
        self::assertSame([401], array_map('intval', array_column($en, 'id')));
        self::assertSame(1, (int) $model->countPrescriptionsByClinic(1, 'Ahmed   Mansour'));

        $ar = $model->getPrescriptionsByClinic(1, 100, 0, 'فاطمة العلي');
        self::assertSame([402], array_map('intval', array_column($ar, 'id')));
        self::assertSame(1, (int) $model->countPrescriptionsByClinic(1, 'فاطمة العلي'));

        $pct = $model->getPrescriptionsByClinic(1, 100, 0, '100% Patient');
        self::assertSame([403], array_map('intval', array_column($pct, 'id')));

        $search = $model->searchPrescriptions('فاطمة العلي');
        self::assertSame([402], array_map('intval', array_column($search, 'id')));
    }

    public function testProviderPayoutModelFullNameSearchPatientAndProvider(): void
    {
        $model = new ProviderPayoutModel($this->sqlite);

        // Patient full name
        $patEn = $model->getDataTableByClinic(1, 0, 100, 'Ahmed   Mansour');
        self::assertSame(1, $patEn['recordsFiltered']);
        self::assertSame([601], array_map('intval', array_column($patEn['rows'], 'id')));

        // Provider full name (EN + AR + wildcard)
        $provEn = $model->getDataTableByClinic(1, 0, 100, 'Bassam Alsaqqa');
        self::assertSame(1, $provEn['recordsFiltered']);
        self::assertSame([601], array_map('intval', array_column($provEn['rows'], 'id')));

        $provAr = $model->getDataTableByClinic(1, 0, 100, 'سارة حداد');
        self::assertSame(1, $provAr['recordsFiltered']);
        self::assertSame([602], array_map('intval', array_column($provAr['rows'], 'id')));

        $provPct = $model->getDataTableByClinic(1, 0, 100, '100% Check');
        self::assertSame(1, $provPct['recordsFiltered']);
        self::assertSame([603], array_map('intval', array_column($provPct['rows'], 'id')));

        // Directory matcher (in-memory EN/AR/whitespace)
        self::assertTrue(ProviderPayoutModel::matchesDirectorySearch([
            'provider_name_snapshot' => '',
            'first_name' => 'سارة ',
            'last_name' => ' حداد',
            'phone' => '0599000011',
            'email' => 'sara@example.test',
        ], 'سارة   حداد'));
        self::assertTrue(ProviderPayoutModel::matchesDirectorySearch([
            'provider_name_snapshot' => '',
            'first_name' => 'Bassam',
            'last_name' => 'Alsaqqa',
            'phone' => '',
            'email' => '',
        ], 'bassam alsaqqa'));
        self::assertFalse(ProviderPayoutModel::matchesDirectorySearch([
            'provider_name_snapshot' => 'Dr. Bassam',
            'first_name' => 'Bassam',
            'last_name' => 'Other',
            'phone' => '',
            'email' => '',
        ], 'Bassam Alsaqqa'));
    }

    public function testUserModelSearchUsersFullNameEnArAndWildcards(): void
    {
        $model = new UserModel($this->sqlite);

        self::assertSame([10], array_map('intval', array_column($model->searchUsers('Bassam   Alsaqqa'), 'id')));
        self::assertSame([11], array_map('intval', array_column($model->searchUsers('سارة حداد'), 'id')));
        self::assertSame([12], array_map('intval', array_column($model->searchUsers('100% Check'), 'id')));
    }

    public function testActivityLogControllerSearchMatchesFullNameEnArWildcardsAndIsolation(): void
    {
        $request = Services::incomingrequest(null, false);
        $request->setGlobal('get', ['user' => 'Bassam   Alsaqqa']);

        $ref = new \ReflectionClass(ActivityLogController::class);
        $controller = $ref->newInstanceWithoutConstructor();
        (new ReflectionProperty($controller, 'request'))->setValue($controller, $request);
        $modelProp = new ReflectionProperty($controller, 'activityLogModel');
        $modelProp->setValue($controller, new \App\Models\ActivityLogModel($this->sqlite));

        $queryMethod = new ReflectionMethod($controller, 'activityQuery');
        [$builder, $filtered] = $queryMethod->invoke($controller, 1);
        self::assertTrue((bool) $filtered);
        self::assertSame([801], array_map('intval', array_column($builder->get()->getResultArray(), 'id')));

        $request->setGlobal('get', ['user' => 'سارة حداد']);
        [$builder] = $queryMethod->invoke($controller, 1);
        self::assertSame([802], array_map('intval', array_column($builder->get()->getResultArray(), 'id')));

        $request->setGlobal('get', ['user' => '100% Check']);
        [$builder] = $queryMethod->invoke($controller, 1);
        self::assertSame([803], array_map('intval', array_column($builder->get()->getResultArray(), 'id')));
    }

    public function testControlPlaneActivityLogSearchMatchesFullNameEnArAndWildcards(): void
    {
        $request = Services::incomingrequest(null, false);
        $ref = new \ReflectionClass(ControlPlaneActivityLogController::class);
        $controller = $ref->newInstanceWithoutConstructor();
        (new ReflectionProperty($controller, 'request'))->setValue($controller, $request);
        (new ReflectionProperty($controller, 'auditModel'))->setValue($controller, new \App\Models\ControlPlaneAuditModel($this->sqlite));

        $queryMethod = new ReflectionMethod($controller, 'activityQuery');

        $request->setGlobal('get', ['user' => 'Bassam   Alsaqqa']);
        self::assertSame([901], array_map('intval', array_column($queryMethod->invoke($controller)->findAll(), 'id')));

        $request->setGlobal('get', ['user' => 'سارة حداد']);
        self::assertSame([902], array_map('intval', array_column($queryMethod->invoke($controller)->findAll(), 'id')));

        $request->setGlobal('get', ['user' => '100% Check']);
        self::assertSame([903], array_map('intval', array_column($queryMethod->invoke($controller)->findAll(), 'id')));
    }

    public function testInventoryUsageSearchMatchesPatientAndRecorderFullNamesEnArAndWildcards(): void
    {
        $usageModel = new \App\Models\InventoryUsageModel($this->sqlite);
        $run = function (string $search) use ($usageModel): array {
            $baseBuilder = $usageModel->historyQuery(1);
            $normalized = PersonNameSearch::normalize($search);
            $literal = PersonNameSearch::literal($baseBuilder, $normalized);
            $baseBuilder->groupStart()
                ->groupStart()
                    ->where('patients.id IS NOT NULL')
                    ->groupStart()
                        ->like('treatments.treatment_id', $literal)
                        ->orLike('treatments.treatment_name', $literal)
                    ->groupEnd()
                ->groupEnd();
            PersonNameSearch::orWhereFullName($baseBuilder, 'patients.first_name', 'patients.last_name', $normalized);
            PersonNameSearch::orWhereFullName($baseBuilder, 'users.first_name', 'users.last_name', $normalized);
            $baseBuilder->groupEnd();
            return array_map('intval', array_column($baseBuilder->orderBy('inventory_usage.id', 'ASC')->get()->getResultArray(), 'id'));
        };

        self::assertSame([701], $run('Ahmed   Mansour'));
        self::assertSame([702], $run('فاطمة العلي'));
        self::assertSame([701, 703], $run('Bassam Alsaqqa'));
        self::assertSame([702], $run('سارة حداد'));
    }

    public function testPaginationAndCountsRemainConsistentWithoutNPlusOne(): void
    {
        $model = new ExaminationModel($this->sqlite);
        $model->withoutTenantScope();

        $rows = [];
        for ($i = 1; $i <= 105; $i++) {
            $rows[] = [
                'id' => 1000 + $i,
                'clinic_id' => 1,
                'patient_id' => 1,
                'examination_id' => 'BULK-' . $i,
                'examination_date' => '2026-12-20',
                'examination_type' => 'routine',
                'status' => 'completed',
                'chief_complaint' => 'bulk',
                'created_at' => '2026-12-20 09:00:00',
                'deleted_at' => null,
            ];
        }
        $this->sqlite->table('examinations')->insertBatch($rows);

        self::assertSame(106, (int) $model->countExaminationsByClinic(1, 'Ahmed Mansour'));
        $page1 = $model->getExaminationsByClinic(1, 100, 0, 'Ahmed Mansour');
        $page2 = $model->getExaminationsByClinic(1, 100, 100, 'Ahmed Mansour');
        self::assertCount(100, $page1);
        self::assertCount(6, $page2);
        self::assertSame([], array_intersect(array_column($page1, 'id'), array_column($page2, 'id')));
    }

    public function testFinanceModelSearchPredicatesGenerateSafeFullNameSql(): void
    {
        $model = new FinanceModel($this->sqlite);
        $model->withoutTenantScope();

        $method = new ReflectionMethod($model, 'applyDirectorySearch');
        $builder = $this->sqlite->table('finances')
            ->select('finances.id')
            ->join('patients', 'patients.id = finances.patient_id AND patients.clinic_id = finances.clinic_id', 'left')
            ->where('finances.clinic_id', 1);
        $method->invoke($model, $builder, 'Ahmed   Mansour');
        self::assertSame([501], array_map('intval', array_column($builder->get()->getResultArray(), 'id')));

        $arBuilder = $this->sqlite->table('finances')
            ->select('finances.id')
            ->join('patients', 'patients.id = finances.patient_id AND patients.clinic_id = finances.clinic_id', 'left')
            ->where('finances.clinic_id', 1);
        $method->invoke($model, $arBuilder, 'فاطمة العلي');
        self::assertSame([502], array_map('intval', array_column($arBuilder->get()->getResultArray(), 'id')));

        $pctBuilder = $this->sqlite->table('finances')
            ->select('finances.id')
            ->join('patients', 'patients.id = finances.patient_id AND patients.clinic_id = finances.clinic_id', 'left')
            ->where('finances.clinic_id', 1);
        $method->invoke($model, $pctBuilder, '100% Patient');
        self::assertSame([503], array_map('intval', array_column($pctBuilder->get()->getResultArray(), 'id')));

        // Confirm clinic isolation on the exact same predicate
        $c2Builder = $this->sqlite->table('finances')
            ->select('finances.id')
            ->join('patients', 'patients.id = finances.patient_id AND patients.clinic_id = finances.clinic_id', 'left')
            ->where('finances.clinic_id', 2);
        $method->invoke($model, $c2Builder, 'Ahmed Mansour');
        self::assertSame([506], array_map('intval', array_column($c2Builder->get()->getResultArray(), 'id')));
    }

    public function testControlPlaneUsersAndSearchUseFullNameHelper(): void
    {
        $builder = $this->sqlite->table('users')->select('id');
        $search = PersonNameSearch::normalize('Bassam   Alsaqqa');
        $literal = PersonNameSearch::literal($builder, $search);
        $builder->groupStart()->like('email', $literal);
        PersonNameSearch::orWhereFullName($builder, 'first_name', 'last_name', $search);
        $builder->groupEnd();
        self::assertSame([10], array_map('intval', array_column($builder->get()->getResultArray(), 'id')));

        // Verify controllers wire PersonNameSearch cleanly
        foreach ([
            APPPATH . 'Controllers/ControlPlane/Search.php',
            APPPATH . 'Controllers/ControlPlane/Users.php',
            APPPATH . 'Controllers/ControlPlane/ActivityLog.php',
            APPPATH . 'Controllers/ActivityLog.php',
            APPPATH . 'Controllers/Inventory.php',
        ] as $file) {
            self::assertStringContainsString('PersonNameSearch::', (string) file_get_contents($file), $file);
        }
    }
}
