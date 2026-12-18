<?php

declare(strict_types=1);

namespace Tests\Support;

abstract class ScheduleImpactFixture extends PhaseBFixture
{
    protected int $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('clinic_rooms')->insert([
            'clinic_id' => $this->clinic, 'name' => 'First', 'is_active' => 1,
            'created_at' => '2026-01-01 09:00:00', 'updated_at' => '2026-01-01 09:00:00',
        ]);
        $this->room = (int) $this->db->insertID();
    }

    protected function payload(array $extra = []): array
    {
        return parent::payload($extra + ['room_id' => $this->room]);
    }
}
