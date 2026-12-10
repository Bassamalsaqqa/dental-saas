<?php $title = 'Appointment Details - ' . ($appointment['appointment_id'] ?? ''); ?>
<?= $this->extend('layouts/print') ?>

<?= $this->section('content') ?>
<div class="min-h-screen bg-white">
    <div class="max-w-4xl mx-auto p-8">
        <div class="bg-white border-2 border-gray-200 rounded-lg shadow-lg overflow-hidden">
            <div class="bg-gradient-to-r from-blue-600 to-indigo-600 text-white p-6">
                <div class="flex justify-between items-center">
                    <div>
                        <h2 class="text-2xl font-bold">APPOINTMENT DETAILS</h2>
                        <p class="text-blue-100">
                            Appointment ID: <?= esc($appointment['appointment_id'] ?? 'N/A') ?>
                        </p>
                    </div>
                    <div class="text-right text-sm">
                        <p>Date: <?= formatDate($appointment['appointment_date']) ?></p>
                        <p>Time: <?= formatTime($appointment['appointment_time']) ?></p>
                        <?php if (!empty($original_appointment)): ?>
                            <p><?= esc(lang('DoctorSchedulingOutcome.originalSchedule')) ?>
                                <bdi><?= esc(formatDate($original_appointment['appointment_date']) . ' · ' . formatTime($original_appointment['appointment_time'])) ?></bdi>
                            </p>
                        <?php endif ?>
                    </div>
                </div>
            </div>

            <div class="p-6 border-b border-gray-200">
                <h3 class="text-lg font-bold text-gray-900 mb-4 flex items-center">
                    <i class="fas fa-user text-blue-600 mr-2"></i>
                    Patient Information
                </h3>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <p class="text-sm text-gray-600">Name:</p>
                        <p class="font-semibold text-gray-900">
                            <?= esc(($appointment['first_name'] ?? '') . ' ' . ($appointment['last_name'] ?? '')) ?>
                        </p>
                    </div>
                    <div>
                        <p class="text-sm text-gray-600">Patient ID:</p>
                        <p class="font-semibold text-gray-900"><?= esc($appointment['patient_number'] ?? 'N/A') ?></p>
                    </div>
                    <div>
                        <p class="text-sm text-gray-600">Phone:</p>
                        <p class="font-semibold text-gray-900"><?= esc($appointment['phone'] ?? 'N/A') ?></p>
                    </div>
                    <div>
                        <p class="text-sm text-gray-600">Email:</p>
                        <p class="font-semibold text-gray-900"><?= esc($appointment['email'] ?? 'N/A') ?></p>
                    </div>
                </div>
            </div>

            <div class="p-6 border-b border-gray-200">
                <h3 class="text-lg font-bold text-gray-900 mb-4 flex items-center">
                    <i class="fas fa-calendar-check text-indigo-600 mr-2"></i>
                    Appointment Details
                </h3>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <p class="text-sm text-gray-600">Type:</p>
                        <p class="font-semibold text-gray-900">
                            <?= esc(ucfirst(str_replace('_', ' ', $appointment['appointment_type'] ?? 'N/A'))) ?>
                        </p>
                    </div>
                    <div>
                        <p class="text-sm text-gray-600">Duration:</p>
                        <p class="font-semibold text-gray-900"><?= esc($appointment['duration'] ?? 'N/A') ?> minutes</p>
                    </div>
                    <?php
                        $bookedByName = trim(($appointment['creator_first_name'] ?? '') . ' ' . ($appointment['creator_last_name'] ?? ''));
                        $assignedDoctor = trim((string) ($appointment['chair_name'] ?? ''));
                    ?>
                    <div>
                        <p class="text-sm text-gray-600">Status:</p>
                        <span class="inline-flex items-center px-3 py-1 text-xs font-bold rounded-full
                            <?= in_array(($appointment['status'] ?? ''), ['confirmed', 'arrived', 'ready'], true) ? 'bg-green-100 text-green-800' :
                                (($appointment['status'] ?? '') === 'completed' ? 'bg-emerald-100 text-emerald-800' :
                                (($appointment['status'] ?? '') === 'cancelled' ? 'bg-red-100 text-red-800' :
                                (($appointment['status'] ?? '') === 'no_show' ? 'bg-orange-100 text-orange-800' : 'bg-blue-100 text-blue-800'))) ?>">
                            <?= esc(ucfirst(str_replace('_', ' ', $appointment['status'] ?? 'scheduled'))) ?>
                        </span>
                    </div>
                    <div>
                        <p class="text-sm text-gray-600"><?= esc(lang(!empty($appointment['provider_user_id']) ? 'UI.appointmentDoctorLabel' : 'UI.appointmentChairLabel')) ?></p>
                        <p class="font-semibold text-gray-900"><?= esc(\App\Libraries\ProviderDisplayLabel::forOption($appointment['provider_user_id'] ?? null, $assignedDoctor) ?: lang('Studio.notAssigned')) ?></p>
                    </div>
                    <div><p class="text-sm text-gray-600"><?= esc(lang('ClinicRooms.required')) ?></p><p class="font-semibold text-gray-900"><?= esc(\App\Libraries\AppointmentRoomLabel::forAppointment($appointment) ?: lang('Studio.notAssigned')) ?></p></div>
                    <div>
                        <p class="text-sm text-gray-600">Booked By:</p>
                        <p class="font-semibold text-gray-900"><?= esc($bookedByName !== '' ? $bookedByName : 'Unknown') ?></p>
                    </div>
                    <div>
                        <p class="text-sm text-gray-600">Created At:</p>
                        <p class="font-semibold text-gray-900"><?= formatDate($appointment['created_at'] ?? date('Y-m-d H:i:s')) ?></p>
                    </div>
                </div>
            </div>

            <div class="p-6">
                <h3 class="text-lg font-bold text-gray-900 mb-4 flex items-center">
                    <i class="fas fa-sticky-note text-amber-600 mr-2"></i>
                    Additional Notes
                </h3>
                <div class="bg-gray-50 p-4 rounded-lg">
                    <?php if (!empty($appointment['notes'])): ?>
                        <p class="text-gray-800 leading-relaxed whitespace-pre-line"><?= htmlspecialchars($appointment['notes']) ?></p>
                    <?php else: ?>
                        <p class="text-gray-600">No additional notes for this appointment.</p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="bg-gray-50 p-6">
                <div class="flex justify-between items-center">
                    <div class="text-sm text-gray-600">
                        <p>Generated on: <?= formatDateTime(date('Y-m-d H:i:s')) ?></p>
                        <p>Appointment ID: <?= esc($appointment['appointment_id'] ?? 'N/A') ?></p>
                    </div>
                    <div class="text-sm text-gray-600 text-right">
                        <p><?= esc($clinic['name']) ?></p>
                        <p><?= esc($clinic['website'] ?? '') ?></p>
                    </div>
                </div>
            </div>
        </div>

        <div class="mt-8">
            <div class="flex justify-center space-x-4">
                <button onclick="window.print()" class="group/btn relative inline-flex items-center justify-center px-8 py-3 bg-gradient-to-r from-blue-500 to-indigo-600 text-white text-sm font-bold rounded-xl shadow-2xl shadow-blue-500/25 hover:shadow-blue-500/40 transition-all duration-500 hover:scale-105 hover:-translate-y-1">
                    <div class="absolute inset-0 bg-gradient-to-r from-blue-600 to-indigo-700 rounded-xl blur opacity-0 group-hover/btn:opacity-100 transition-opacity duration-300"></div>
                    <i class="fas fa-print mr-3 relative z-10 group-hover/btn:scale-110 transition-transform duration-300"></i>
                    <span class="relative z-10">Print Appointment</span>
                </button>
                <a href="<?= base_url('appointment/' . ($appointment['id'] ?? $appointment['appointment_id'])) ?>" class="group/btn relative inline-flex items-center justify-center px-8 py-3 bg-gradient-to-r from-gray-500 to-slate-600 text-white text-sm font-bold rounded-xl shadow-2xl shadow-gray-500/25 hover:shadow-gray-500/40 transition-all duration-500 hover:scale-105 hover:-translate-y-1">
                    <div class="absolute inset-0 bg-gradient-to-r from-gray-600 to-slate-700 rounded-xl blur opacity-0 group-hover/btn:opacity-100 transition-opacity duration-300"></div>
                    <i class="fas fa-arrow-left mr-3 relative z-10 group-hover/btn:scale-110 transition-transform duration-300"></i>
                    <span class="relative z-10">Back to Details</span>
                </a>
                <a href="<?= base_url('appointment') ?>" class="group/btn relative inline-flex items-center justify-center px-8 py-3 bg-gradient-to-r from-blue-500 to-cyan-600 text-white text-sm font-bold rounded-xl shadow-2xl shadow-blue-500/25 hover:shadow-blue-500/40 transition-all duration-500 hover:scale-105 hover:-translate-y-1">
                    <div class="absolute inset-0 bg-gradient-to-r from-blue-600 to-cyan-700 rounded-xl blur opacity-0 group-hover/btn:opacity-100 transition-opacity duration-300"></div>
                    <i class="fas fa-calendar mr-3 relative z-10 group-hover/btn:scale-110 transition-transform duration-300"></i>
                    <span class="relative z-10">All Appointments</span>
                </a>
            </div>
        </div>
    </div>
</div>

<?= $this->endSection() ?>
