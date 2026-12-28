<?php

namespace App\Support;

use App\Models\Guardian;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The signed-in user's own profile: every field they may see, and which of them they may change.
 * This is the only place that decides it. The app draws what sections() returns, and update()
 * refuses every field that is not marked editable here.
 */
class SelfProfile
{
    private const BLOOD_GROUPS = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];

    private const PHONE = ['string', 'max:30', 'regex:/^\+?[0-9][0-9\s\-()]{6,}$/'];

    private Student|Guardian|Teacher|null $record;

    public function __construct(private User $user)
    {
        // The school's own record of this person. Relations keep the school_id scope.
        $this->record = match ($user->role) {
            'student' => $user->student()->with('schoolClass', 'section', 'academicSession', 'guardian', 'transportRoute')->first(),
            'parent' => $user->guardian()->first(),
            default => $user->teacher()->first(),   // teachers and office staff
        };
    }

    /** Names are official records: only the school admin changes them. */
    public static function canRename(User $user): bool
    {
        return $user->isSchoolAdmin();
    }

    public function toArray(): array
    {
        return [
            'name' => $this->name(),
            'role' => $this->user->role,
            // A photo the user chose wins; otherwise the photo in the school's record.
            'photo' => $this->user->avatar ?: ($this->record?->photo ?? null),
            'sections' => $this->sections(),
        ];
    }

    /** Saves the changes, or throws a 422 that names each field the user may not change. */
    public function update(array $input): void
    {
        $fields = collect($this->sections())->flatMap(fn ($s) => $s['fields'])->keyBy('key');

        $locked = $fields->reject(fn ($f) => $f['editable'])->keys()->intersect(array_keys($input));
        if ($locked->isNotEmpty()) {
            throw ValidationException::withMessages(
                $locked->mapWithKeys(fn ($k) => [$k => $fields[$k]['label'].' can only be changed by the school office.'])->all()
            );
        }

        $rules = array_intersect_key($this->rules(), $fields->filter(fn ($f) => $f['editable'])->all());
        $data = Validator::make($input, $rules, ['phone.regex' => 'Enter a valid phone number.', 'alternate_phone.regex' => 'Enter a valid phone number.'])->validate();

        DB::transaction(function () use ($data) {
            $this->record?->update($data);
            // The login keeps its own copy of the name and phone.
            if ($account = array_intersect_key($data, ['name' => 1, 'phone' => 1])) {
                $this->user->update($account);
            }
        });
    }

    private function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            // Fee and attendance messages go to the parent's number, so it cannot be emptied.
            'phone' => $this->record instanceof Guardian ? ['sometimes', 'required', ...self::PHONE] : ['nullable', ...self::PHONE],
            'alternate_phone' => ['nullable', ...self::PHONE],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:1000'],
            'occupation' => ['nullable', 'string', 'max:255'],
            'blood_group' => ['nullable', Rule::in(self::BLOOD_GROUPS)],
        ];
    }

    private function sections(): array
    {
        $r = $this->record;

        $sections = match (true) {
            $r instanceof Student => $this->student($r),
            $r instanceof Guardian => $this->guardian($r),
            $r instanceof Teacher => $this->staff($r),
            default => ['Personal details' => [
                $this->nameField(),
                $this->field('phone', 'Phone', $this->user->phone, 'phone', true),
            ]],
        };
        $sections['Login'] = [$this->field('login_email', 'Login email', $this->user->email, 'email')];

        return collect($sections)->map(fn ($fields, $title) => ['title' => $title, 'fields' => $fields])->values()->all();
    }

    private function student(Student $s): array
    {
        return [
            'Contact' => [
                $this->field('phone', 'Phone', $s->phone, 'phone', true),
                $this->field('email', 'Contact email', $s->email, 'email', true),
                $this->field('address', 'Address', $s->address, 'textarea', true),
            ],
            'Personal details' => [
                $this->nameField(),
                $this->field('gender', 'Gender', ucfirst((string) $s->gender)),
                $this->field('date_of_birth', 'Date of birth', $s->date_of_birth?->toDateString(), 'date'),
                $this->field('blood_group', 'Blood group', $s->blood_group, 'select', true, self::BLOOD_GROUPS),
                $this->field('b_form', 'B-Form no.', $s->b_form),
                $this->field('religion', 'Religion', $s->religion),
                $this->field('nationality', 'Nationality', $s->nationality),
            ],
            'Class & admission' => [
                $this->field('admission_no', 'Admission no.', $s->admission_no),
                $this->field('roll_no', 'Roll no.', $s->roll_no),
                $this->field('school_class_id', 'Class', $s->schoolClass?->name),
                $this->field('section_id', 'Section', $s->section?->name),
                $this->field('academic_session_id', 'Session', $s->academicSession?->name),
                $this->field('admission_date', 'Admission date', $s->admission_date?->toDateString(), 'date'),
                $this->field('status', 'Status', ucfirst((string) $s->status)),
                $this->field('transport_route_id', 'Transport route', $s->transportRoute?->name),
            ],
            'Parent / guardian' => [
                $this->field('guardian_id', 'Name', $s->guardian?->name),
                $this->field('guardian_relation', 'Relation', $s->guardian?->relation),
                $this->field('guardian_phone', 'Phone', $s->guardian?->phone, 'phone'),
            ],
            'Previous school' => [
                $this->field('previous_school', 'School', $s->previous_school),
                $this->field('previous_school_city', 'City', $s->previous_school_city),
                $this->field('previous_class', 'Class', $s->previous_class),
                $this->field('previous_result', 'Result', $s->previous_result),
                $this->field('slc_no', 'SLC no.', $s->slc_no),
                $this->field('previous_leaving_date', 'Leaving date', $s->previous_leaving_date?->toDateString(), 'date'),
                $this->field('previous_leaving_reason', 'Leaving reason', $s->previous_leaving_reason),
            ],
        ];
    }

    private function guardian(Guardian $g): array
    {
        return [
            'Contact' => [
                $this->field('phone', 'Phone', $g->phone, 'phone', true),
                $this->field('alternate_phone', 'Alternate phone', $g->alternate_phone, 'phone', true),
                $this->field('email', 'Contact email', $g->email, 'email', true),
                $this->field('address', 'Address', $g->address, 'textarea', true),
            ],
            'Personal details' => [
                $this->nameField(),
                $this->field('relation', 'Relation', $g->relation),
                $this->field('cnic', 'CNIC', $g->cnic),
                $this->field('occupation', 'Occupation', $g->occupation, 'text', true),
            ],
        ];
    }

    private function staff(Teacher $t): array
    {
        return [
            'Contact' => [
                $this->field('phone', 'Phone', $t->phone, 'phone', true),
                $this->field('email', 'Contact email', $t->email, 'email', true),
                $this->field('address', 'Address', $t->address, 'textarea', true),
            ],
            'Personal details' => [
                $this->nameField(),
                $this->field('gender', 'Gender', ucfirst((string) $t->gender)),
                $this->field('date_of_birth', 'Date of birth', $t->date_of_birth?->toDateString(), 'date'),
                $this->field('cnic', 'CNIC', $t->cnic),
            ],
            'Job details' => [
                $this->field('employee_no', 'Employee no.', $t->employee_no),
                $this->field('designation', 'Designation', $t->designation),
                $this->field('department', 'Department', $t->department),
                $this->field('staff_type', 'Staff type', $t->staff_type === 'non_teaching' ? 'Non-teaching' : 'Teaching'),
                $this->field('qualification', 'Qualification', $t->qualification),
                $this->field('joining_date', 'Joining date', $t->joining_date?->toDateString(), 'date'),
                $this->field('status', 'Status', ucfirst((string) $t->status)),
            ],
        ];
    }

    private function name(): string
    {
        return (string) (($this->record instanceof Student ? $this->record->full_name : $this->record?->name) ?: $this->user->name);
    }

    private function nameField(): array
    {
        return $this->field('name', 'Full name', $this->name(), 'text', self::canRename($this->user));
    }

    private function field(string $key, string $label, ?string $value, string $type = 'text', bool $editable = false, ?array $options = null): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $value === '' ? null : $value, 'type' => $type, 'editable' => $editable]
            + ($options ? ['options' => $options] : []);
    }
}
