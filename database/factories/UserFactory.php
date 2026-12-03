<?php

namespace Database\Factories;

use App\Models\User;
use App\Services\PatientNumberGenerator;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Indicate that the user is an admin.
     */
    public function admin(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => 'admin',
        ]);
    }

    /**
     * Indicate that the user is a receptionist.
     */
    public function receptionist(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => 'receptionist',
        ]);
    }

    /**
     * Indicate that the user is an accountant.
     */
    public function accountant(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => 'accountant',
        ]);
    }

    /**
     * Indicate that the user is a doctor.
     */
    public function doctor(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => 'doctor',
        ]);
    }

    /**
     * Indicate that the user is a patient.
     */
    public function patient(): static
    {
        return $this
            ->afterCreating(function (User $user) {
                if ($user->role !== 'patient' || $user->patient_number !== null) {
                    return;
                }

                $user->patient_number = app(PatientNumberGenerator::class)->generate($user->created_at);
                $user->saveQuietly();
            })
            ->state(fn (array $attributes) => [
                'role' => 'patient',
            ]);
    }
}
