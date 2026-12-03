<?php

namespace App\Http\Requests\Admin;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BookPatientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $minTime = Carbon::now()->subMinutes(15);

        return [
            'patient_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where(fn (Builder $query) => $query->where('role', 'patient')),
            ],
            'category' => ['required', 'string', Rule::in(self::categories())],
            'doctor_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where(fn (Builder $query) => $query->where('role', 'doctor')),
            ],
            'scheduled_at' => ['required', 'date', 'after:'.$minTime->toDateTimeString()],
            'consultation_type' => ['required', Rule::in(['text', 'audio', 'video'])],
            'reason' => ['required', 'string', 'max:5000'],
            'notes' => ['nullable', 'string'],
        ];
    }

    /**
     * @return list<string>
     */
    public static function categories(): array
    {
        return [
            'General Doctor',
            'Physician',
            'Surgeon',
            'Paediatrician',
            'Nurse',
            'Pharmacist',
            'Gynecologist',
            'Dentist',
        ];
    }
}
