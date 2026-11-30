<?php

namespace Tests\Feature;

use App\Models\ArbitrationCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CaseSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_percent_and_underscore_are_searched_literally(): void
    {
        $staff = User::create(['email' => 'staff@test.local', 'password_hash' => Hash::make('x'), 'role' => 'staff', 'status' => 'active']);
        ArbitrationCase::create([
            'case_number' => 'AAK/TEST/001', 'dispute_value' => 0, 'currency' => 'KES', 'category' => 'construction',
            'description' => 'test dispute', 'basis' => 'contractual_clause', 'sla_tier' => 'standard',
            'status' => 'ongoing', 'created_by' => $staff->id,
        ]);

        $this->actingAs($staff)->getJson('/api/cases?q=TEST')->assertOk()->assertJsonPath('total', 1);
        $this->actingAs($staff)->getJson('/api/cases?q=%25')->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($staff)->getJson('/api/cases?q=_')->assertOk()->assertJsonPath('total', 0);
    }
}
