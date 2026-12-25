<?php

namespace App\Services;

use App\Models\MessageTemplate;
use App\Models\Setting;

/** Texts of the automatic messages. Each school can change them; {placeholders} are filled in when sending. */
class MessageTemplates
{
    private const STUDENT = ['student_name', 'parent_name', 'class_name', 'section_name', 'admission_no'];

    /** event => label, setting that switches it on (null = always / by button), placeholders, default text. */
    public const EVENTS = [
        'absent' => [
            'label' => 'Student absent', 'setting' => 'sms_on_absence', 'vars' => [...self::STUDENT, 'date'],
            'body' => 'Dear Parent, {student_name} is absent from school today ({date}). - {school_name}',
        ],
        'voucher' => [
            'label' => 'Fee voucher generated', 'setting' => 'sms_on_voucher', 'vars' => [...self::STUDENT, 'fee_amount', 'currency', 'month', 'due_date', 'invoice_no', 'date'],
            'body' => 'Dear Parent, fee voucher of {student_name} for {month} is ready. Amount: {currency} {fee_amount}, due date: {due_date}. - {school_name}',
        ],
        'reminder' => [
            'label' => 'Fee overdue reminder', 'setting' => 'sms_on_overdue', 'vars' => [...self::STUDENT, 'fee_amount', 'currency', 'due_date', 'date'],
            'body' => 'Dear Parent, fee of {currency} {fee_amount} is outstanding for {student_name}. Kindly pay at the earliest. - {school_name}',
        ],
        'payment' => [
            'label' => 'Fee payment received', 'setting' => 'sms_on_payment', 'vars' => [...self::STUDENT, 'fee_amount', 'currency', 'balance', 'invoice_no', 'receipt_no', 'date'],
            'body' => 'Received {currency} {fee_amount} for {student_name} (Invoice {invoice_no}). Balance: {currency} {balance}. Thank you. - {school_name}',
        ],
        'result' => [
            'label' => 'Exam result published', 'setting' => 'sms_on_result', 'vars' => [...self::STUDENT, 'exam_name', 'obtained_marks', 'total_marks', 'percentage', 'grade', 'result', 'position', 'date'],
            'body' => 'Dear Parent, result of {student_name} for {exam_name}: {obtained_marks}/{total_marks} ({percentage}%), grade {grade}. - {school_name}',
        ],
        'notice' => [
            'label' => 'Notice for parents', 'setting' => 'sms_on_notice', 'vars' => ['title', 'body', 'date'],
            'body' => "{title}\n{body}\n- {school_name}",
        ],
    ];

    public const SAMPLE = [
        'student_name' => 'Ali Khan', 'parent_name' => 'Imran Khan', 'class_name' => 'Class 5', 'section_name' => 'A', 'admission_no' => 'ADM-0001',
        'fee_amount' => '5,500', 'currency' => 'PKR', 'month' => 'January 2027', 'due_date' => '10-Jan-2027', 'invoice_no' => 'INV-202701-000001',
        'receipt_no' => 'RCP-000001', 'balance' => '0', 'exam_name' => 'Mid Term', 'obtained_marks' => '430', 'total_marks' => '500',
        'percentage' => '86', 'grade' => 'A', 'result' => 'Pass', 'position' => '3', 'title' => 'School holiday',
        'body' => 'School will remain closed on Friday.', 'date' => '01-Jan-2027',
    ];

    public static function vars(string $event): array
    {
        return [...self::EVENTS[$event]['vars'], 'school_name'];
    }

    public static function enabled(string $event): bool
    {
        return (bool) Setting::get(self::EVENTS[$event]['setting']);
    }

    /** All events with the school's own text (or the default one), for the settings page. */
    public static function all(): array
    {
        $own = MessageTemplate::query()->get()->keyBy('event');

        return collect(self::EVENTS)->map(fn ($e, $key) => [
            'event' => $key,
            'label' => $e['label'],
            'enabled' => self::enabled($key),
            'body' => $own->get($key)?->body ?? $e['body'],
            'default_body' => $e['body'],
            'meta_template' => $own->get($key)?->meta_template ?? '',
            'placeholders' => self::vars($key),
        ])->values()->all();
    }

    /** Placeholders in a text that this event does not have, e.g. a spelling mistake. */
    public static function unknown(string $event, string $body): array
    {
        preg_match_all('/\{([^{}\s]+)\}/', $body, $m);

        return array_values(array_diff(array_unique($m[1]), self::vars($event)));
    }

    /**
     * Texts for many messages of one event: call once, then use the closure per parent.
     *
     * @return callable(array $vars): array{0: string, 1: ?array} text and data for an approved Meta template
     */
    public static function renderer(string $event, ?string $customBody = null): callable
    {
        $own = MessageTemplate::query()->where('event', $event)->first();
        $body = $customBody ?: ($own?->body ?: self::EVENTS[$event]['body']);
        $metaName = $customBody ? null : $own?->meta_template;     // the approved template belongs to the saved text
        preg_match_all('/\{([a-z_]+)\}/', $body, $used);
        $common = ['school_name' => (string) Setting::get('school_name'), 'currency' => (string) Setting::get('currency', 'PKR'), 'date' => now()->format('d-M-Y')];

        return function (array $vars) use ($event, $body, $metaName, $used, $common) {
            $vars = array_intersect_key($vars + $common, array_flip(self::vars($event)));
            $map = [];
            foreach ($vars as $k => $v) {
                $map['{'.$k.'}'] = (string) $v;
            }

            return [
                trim(strtr($body, $map)),
                $metaName ? ['template' => $metaName, 'params' => array_map(fn ($k) => (string) ($vars[$k] ?? ''), $used[1])] : null,
            ];
        };
    }
}
