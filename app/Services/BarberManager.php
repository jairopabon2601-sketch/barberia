<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\Barber;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class BarberManager
{
    /** @return array<string, array<int, mixed>> */
    public static function rules(?Barber $barber = null): array
    {
        $userId = $barber?->user_id;

        return [
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($userId)],
            'password' => [$barber ? 'nullable' : 'required', Password::min(8)],
            'is_active' => ['boolean'],
        ];
    }

    /** @param array<string, mixed> $data */
    public function save(array $data, ?Barber $barber = null): Barber
    {
        return DB::transaction(function () use ($data, $barber) {
            $active = $data['is_active'] ?? true;
            $user = ($barber !== null ? $barber->user : null) ?? new User(['role' => Role::Barber]);

            $user->fill([
                'name' => $data['name'],
                'email' => $data['email'],
                'is_active' => $active,
            ]);
            if (! empty($data['password'])) {
                $user->password = $data['password'];
            }
            $user->email_verified_at ??= Carbon::instance(now());
            $user->save();

            $barber ??= new Barber;
            $barber->fill(['user_id' => $user->id, 'name' => $data['name'], 'is_active' => $active])->save();

            return $barber;
        });
    }

    /** El administrador también atiende: se le crea su perfil de barbero. */
    public function ensureForUser(User $user): Barber
    {
        return Barber::firstOrCreate(['user_id' => $user->id], ['name' => $user->name, 'is_active' => true]);
    }

    public function toggle(Barber $barber): Barber
    {
        $active = ! $barber->is_active;
        $barber->update(['is_active' => $active]);
        $barber->user?->update(['is_active' => $active]);

        return $barber;
    }
}
