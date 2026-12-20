<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class DoctorReceptionistAccessTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string RECEPTIONISTS_URL = '/api/me/receptionists';

    public function test_a_doctor_can_grant_list_and_revoke_access_to_their_own_bookings(): void
    {
        $doctor = User::factory()->doctor()->create();
        $otherDoctor = User::factory()->doctor()->create();
        $receptionist = User::factory()->receptionist()->create();
        $otherReceptionist = User::factory()->receptionist()->create();
        $otherDoctor->receptionists()->attach([$receptionist->id, $otherReceptionist->id]);
        $this->authenticate($doctor);

        $path = self::RECEPTIONISTS_URL.'/'.$receptionist->id;
        $this->getJson(self::RECEPTIONISTS_URL)->assertOk()->assertJsonCount(0, 'data');
        $this->putJson($path, ['doctor_id' => $otherDoctor->id])->assertNoContent();
        $this->putJson($path)->assertNoContent();

        $this->getJson(self::RECEPTIONISTS_URL)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $receptionist->id)
            ->assertJsonPath('data.0.role', 'receptionist')
            ->assertJsonPath('meta.total', 1);
        $this->assertDatabaseCount('doctor_receptionists', 3);

        $this->deleteJson($path)->assertNoContent();
        $this->deleteJson($path)->assertNoContent();
        $this->getJson(self::RECEPTIONISTS_URL)->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseMissing('doctor_receptionists', [
            'doctor_id' => $doctor->id,
            'receptionist_id' => $receptionist->id,
        ]);
        $this->assertDatabaseHas('doctor_receptionists', [
            'doctor_id' => $otherDoctor->id,
            'receptionist_id' => $receptionist->id,
        ]);
    }

    public function test_guests_patients_and_receptionists_cannot_manage_access(): void
    {
        $receptionist = User::factory()->receptionist()->create();
        $path = self::RECEPTIONISTS_URL.'/'.$receptionist->id;

        $this->getJson(self::RECEPTIONISTS_URL)->assertUnauthorized();
        $this->putJson($path)->assertUnauthorized();
        $this->deleteJson($path)->assertUnauthorized();

        foreach ([User::factory()->create(), $receptionist] as $user) {
            $this->authenticate($user);
            $this->getJson(self::RECEPTIONISTS_URL)->assertForbidden();
            $this->putJson($path)->assertForbidden();
            $this->deleteJson($path)->assertForbidden();
        }

        $this->assertDatabaseCount('doctor_receptionists', 0);
    }

    public function test_a_doctor_cannot_grant_access_to_a_patient_or_another_doctor(): void
    {
        $doctor = User::factory()->doctor()->create();
        $patient = User::factory()->create();
        $otherDoctor = User::factory()->doctor()->create();
        $this->authenticate($doctor);

        $this->putJson(self::RECEPTIONISTS_URL.'/'.$patient->id)->assertNotFound();
        $this->putJson(self::RECEPTIONISTS_URL.'/'.$otherDoctor->id)->assertNotFound();
        $this->assertDatabaseCount('doctor_receptionists', 0);
    }

    private function authenticate(User $user): void
    {
        Auth::forgetGuards();
        $this->withToken($user->createToken('manage-receptionist-access')->plainTextToken);
    }
}
