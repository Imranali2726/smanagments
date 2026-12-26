<?php

namespace Tests\Feature;

use App\Jobs\DeliverMessage;
use App\Models\Exam;
use App\Models\FeeInvoice;
use App\Models\FeeStructure;
use App\Models\FeeType;
use App\Models\Guardian;
use App\Models\Mark;
use App\Models\Notice;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Setting;
use App\Models\SmsLog;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Services\PlatformServices;
use App\Services\SmsService;
use App\Support\OutboundUrl;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** No test here can reach a real provider: every request is faked and unexpected ones fail. */
class SchoolWhatsappTest extends TestCase
{
    use RefreshDatabase;

    private School $a;

    private School $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->addMysqlFunctions();
        PlatformServices::flush();
        Http::preventStrayRequests();
        OutboundUrl::$resolver = fn ($host) => $host === 'internal.example' ? ['192.168.1.5'] : ['93.184.216.34'];
        $this->a = School::create(['name' => 'School A', 'subdomain' => 'school-a']);
        $this->b = School::create(['name' => 'School B', 'subdomain' => 'school-b']);
        $this->login($this->a);
    }

    protected function tearDown(): void
    {
        OutboundUrl::$resolver = null;
        Tenant::set(null);
        parent::tearDown();
    }

    /* ---------- settings ---------- */

    public function test_token_is_encrypted_and_never_returned(): void
    {
        $res = $this->putJson('/api/sms/whatsapp', $this->account(['token' => 'secret-A']))->assertOk()->assertJsonPath('account.token_set', true);
        $show = $this->getJson('/api/sms/whatsapp')->assertOk()->assertJsonPath('account.live', true);
        $settings = $this->getJson('/api/settings')->assertOk();

        foreach ([$res, $show, $settings] as $r) {
            $this->assertStringNotContainsString('secret-A', $r->getContent());
        }
        $raw = DB::table('whatsapp_accounts')->value('token');
        $this->assertStringNotContainsString('secret-A', $raw);
        $this->assertStringNotContainsString($raw, $show->getContent());
        $this->assertSame('secret-A', WhatsappAccount::withoutGlobalScopes()->first()->plainToken());
    }

    public function test_each_school_sees_and_changes_only_its_own_account(): void
    {
        $this->putJson('/api/sms/whatsapp', $this->account(['token' => 'secret-A', 'instance_id' => 'inst-A']))->assertOk();

        $this->login($this->b);
        $this->getJson('/api/sms/whatsapp')->assertOk()->assertJsonPath('account.instance_id', null)->assertJsonPath('account.token_set', false);
        $this->putJson('/api/sms/whatsapp', $this->account(['token' => 'secret-B', 'instance_id' => 'inst-B']))->assertOk();
        $this->deleteJson('/api/sms/whatsapp')->assertOk();

        $this->assertSame(['inst-A'], WhatsappAccount::withoutGlobalScopes()->pluck('instance_id')->all());
        Tenant::set(null);
        $this->assertNull(WhatsappAccount::current());
    }

    public function test_only_the_school_admin_can_open_the_settings(): void
    {
        foreach (['principal', 'teacher', 'parent'] as $role) {
            $this->login($this->a, $role);
            $this->getJson('/api/sms/whatsapp')->assertForbidden();
            $this->putJson('/api/sms/whatsapp', $this->account())->assertForbidden();
            $this->postJson('/api/sms/whatsapp/test', ['to' => '03001234567'])->assertForbidden();
        }
    }

    public function test_empty_token_keeps_the_saved_one_but_not_for_another_provider(): void
    {
        $this->putJson('/api/sms/whatsapp', $this->account(['token' => 'secret-A']))->assertOk();
        $this->putJson('/api/sms/whatsapp', $this->account(['token' => null, 'sender' => '03009999999']))->assertOk();
        $this->assertSame('secret-A', WhatsappAccount::withoutGlobalScopes()->first()->plainToken());

        $this->putJson('/api/sms/whatsapp', $this->account(['token' => null, 'api_url' => 'https://other.example/send']))->assertJsonValidationErrors('token');
    }

    public function test_private_and_insecure_addresses_are_refused(): void
    {
        foreach (['http://gateway.example/send', 'https://127.0.0.1/x', 'https://169.254.169.254/x', 'https://[::1]/x', 'https://internal.example/x', 'https://u:p@gateway.example/x'] as $url) {
            $this->putJson('/api/sms/whatsapp', $this->account(['api_url' => $url]))->assertJsonValidationErrors('api_url');
        }
    }

    /* ---------- test message ---------- */

    public function test_test_message_uses_the_saved_gateway_and_hides_the_token(): void
    {
        $this->putJson('/api/sms/whatsapp', $this->account(['token' => 'secret-A', 'instance_id' => 'inst-A', 'options' => ['p_sender' => 'from']]))->assertOk();
        Http::fake(['*' => Http::response(['sent' => 'true', 'echo' => 'secret-A'])]);

        $this->postJson('/api/sms/whatsapp/test', ['to' => '0300 1234567'])->assertOk()->assertJsonPath('ok', true)->assertDontSee('secret-A');

        Http::assertSent(fn (Request $r) => $r->url() === 'https://gateway.example/inst-A/send' && $r['token'] === 'secret-A'
            && $r['to'] === '923001234567' && $r['from'] === '923007654321');
        $log = SmsLog::withoutGlobalScopes()->first();
        $this->assertSame(['test', 'sent', 'school', $this->a->id], [$log->event, $log->status, $log->account, $log->school_id]);
        $this->assertStringNotContainsString('secret-A', $log->response);
        $this->getJson('/api/sms/whatsapp')->assertJsonPath('account.last_test_ok', true);
    }

    public function test_a_200_reply_with_an_error_is_a_failure(): void
    {
        $this->connect($this->a, 'secret-A');
        Http::fake(['*' => Http::response(['error' => 'Wrong token'])]);
        $this->postJson('/api/sms/whatsapp/test', ['to' => '03001234567'])->assertOk()->assertJsonPath('ok', false);
    }

    /* ---------- sending ---------- */

    public function test_every_school_sends_through_its_own_account_in_queue_jobs(): void
    {
        config(['queue.default' => 'database']);
        Http::fake(['*' => Http::response(['sent' => 'true'])]);
        foreach ([[$this->a, 'A'], [$this->b, 'B']] as [$school, $x]) {
            $this->connect($school, "secret-$x", "inst-$x");
            $student = $this->student($school, $x, $x === 'A' ? '03001111111' : '03002222222');
            $this->login($school);
            $this->postJson('/api/attendance', $this->absent($student))->assertOk()->assertJsonPath('sms_sent', 1);
        }
        Http::assertNothingSent();
        $this->assertSame(2, DB::table('jobs')->count());
        $this->assertStringNotContainsString('secret', DB::table('jobs')->pluck('payload')->implode(''));

        Tenant::set(null);   // a worker has no school of its own
        Artisan::call('queue:work', ['--stop-when-empty' => true]);

        $sent = Http::recorded()->map(fn ($r) => [$r[0]->url(), $r[0]['token'], $r[0]['to']])->all();
        $this->assertSame([
            ['https://gateway.example/inst-A/send', 'secret-A', '923001111111'],
            ['https://gateway.example/inst-B/send', 'secret-B', '923002222222'],
        ], $sent);
        $this->assertSame(['sent', 'sent'], SmsLog::withoutGlobalScopes()->orderBy('id')->pluck('status')->all());
        $this->assertNull(Tenant::id());
    }

    public function test_a_job_cannot_send_another_schools_message(): void
    {
        $this->connect($this->a, 'secret-A');
        $this->connect($this->b, 'secret-B');
        Tenant::set($this->a);
        Queue::fake();
        app(SmsService::class)->send('03001234567', 'Hello', null, 'whatsapp');
        $log = SmsLog::first();
        Tenant::run($this->b, fn () => app(SmsService::class)->process($log->id, false, false));

        Http::assertNothingSent();
        $this->assertSame('queued', $log->fresh()->status);
    }

    public function test_disconnected_school_never_falls_back_to_the_platform_account(): void
    {
        $this->connect($this->a, 'secret-A');
        Queue::fake();
        Tenant::set($this->a);
        app(SmsService::class)->send('03001234567', 'Hello', null, 'whatsapp');
        WhatsappAccount::current()->delete();
        PlatformServices::save('whatsapp', ['driver' => 'cloud', 'token' => 'platform', 'phone_number_id' => '1']);

        $log = SmsLog::first();
        (new DeliverMessage($log->id, $this->a->id))->handle(app(SmsService::class));

        Http::assertNothingSent();
        $this->assertSame('failed', $log->fresh()->status);
    }

    public function test_busy_provider_is_tried_again_but_a_timeout_is_not(): void
    {
        config(['queue.default' => 'database']);
        $this->connect($this->a, 'secret-A');
        Tenant::set($this->a);
        Http::fakeSequence()->push('busy', 503)->push(['sent' => 'true'])->pushResponse(fn () => throw new ConnectionException('cURL error 28: timed out'));
        app(SmsService::class)->send('03001234567', 'One', null, 'whatsapp');

        Artisan::call('queue:work', ['--stop-when-empty' => true]);
        $this->assertSame('queued', SmsLog::first()->status);
        $this->travel(31)->seconds();
        Artisan::call('queue:work', ['--stop-when-empty' => true]);
        $this->assertSame('sent', SmsLog::first()->status);

        app(SmsService::class)->send('03001234567', 'Two', null, 'whatsapp');
        Artisan::call('queue:work', ['--stop-when-empty' => true]);
        $this->assertSame('failed', SmsLog::orderByDesc('id')->first()->status);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_own_whatsapp_does_not_use_the_sms_quota(): void
    {
        $this->a->forceFill(['sms_limit' => 0])->save();
        $this->connect($this->a, 'secret-A');
        Http::fake(['*' => Http::response(['sent' => 'true'])]);

        $this->postJson('/api/sms/send', ['audience' => 'custom', 'numbers' => ['03001234567'], 'message' => 'Hi', 'channel' => 'whatsapp'])
            ->assertOk()->assertJsonPath('sent', 1);
        $this->assertSame(0, (int) $this->a->fresh()->sms_used);
        PlatformServices::save('sms', ['driver' => 'http', 'url' => 'https://sms.example/send']);
        $this->postJson('/api/sms/send', ['audience' => 'custom', 'numbers' => ['03001234567'], 'message' => 'Hi', 'channel' => 'both'])->assertStatus(422);
    }

    public function test_platform_messages_that_fail_give_their_credit_back(): void
    {
        PlatformServices::save('whatsapp', ['driver' => 'cloud', 'token' => 'platform', 'phone_number_id' => '1']);
        $this->a->forceFill(['wa_common' => true, 'wa_limit' => 5])->save();
        Http::fakeSequence()->push(['messages' => []])->push(['error' => ['message' => 'no']], 400);
        foreach (['One', 'Two'] as $m) {
            $this->postJson('/api/sms/send', ['audience' => 'custom', 'numbers' => ['03001234567'], 'message' => $m, 'channel' => 'whatsapp'])->assertOk();
        }
        $this->assertSame(['sent', 'failed'], SmsLog::withoutGlobalScopes()->orderBy('id')->pluck('status')->all());
        $this->assertSame([1, 0], [(int) $this->a->fresh()->wa_used, (int) $this->a->fresh()->sms_used]);
    }

    /* ---------- common number: super admin control ---------- */

    public function test_common_number_is_off_until_the_super_admin_allows_the_school(): void
    {
        $this->commonNumber();
        $student = $this->student($this->a, 'Ali', '03001234567');
        Tenant::run($this->a, fn () => Setting::put('notification_channel', 'whatsapp'));

        $this->sendWhatsapp()->assertStatus(422);
        $this->postJson('/api/attendance', $this->absent($student))->assertOk()->assertJsonPath('sms_sent', 0);
        Http::assertNothingSent();
        $this->assertSame(['blocked'], SmsLog::withoutGlobalScopes()->pluck('status')->all());

        $this->allow($this->a, 100);
        $this->login($this->a);
        $this->sendWhatsapp()->assertOk()->assertJsonPath('sent', 1);
        $this->login($this->b);
        $this->sendWhatsapp()->assertStatus(422);   // allowing A does not allow B
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer platform'));

        $this->allow($this->a, 100, false);
        $this->login($this->a);
        $this->sendWhatsapp()->assertStatus(422);
        Http::assertSentCount(1);
    }

    public function test_monthly_limit_stops_messages_tells_the_admin_once_and_starts_again_next_month(): void
    {
        $this->travelTo('2027-01-31 10:00:00');
        User::create(['name' => 'Super', 'email' => 'super@example.test', 'password' => 'not-a-real-password', 'role' => User::SUPER_ADMIN, 'is_active' => true]);
        $this->commonNumber();
        $this->allow($this->a, 2);
        $this->login($this->a);
        $this->sendWhatsapp(['03001111111', '03002222222', '03003333333'])->assertOk()->assertJsonPath('sent', 2)->assertJsonPath('blocked', 1);
        $this->sendWhatsapp()->assertStatus(422);
        Http::assertSentCount(2);
        $this->assertSame(1, \App\Models\Message::withoutGlobalScopes()->where('subject', 'WhatsApp limit reached')->count());
        $this->assertSame(0, (int) $this->b->fresh()->wa_used);

        $this->travelTo('2027-02-01 10:00:00');
        $this->sendWhatsapp()->assertOk()->assertJsonPath('sent', 1);
        $this->assertSame([1, '2027-02'], [(int) $this->a->fresh()->wa_used, $this->a->fresh()->wa_month]);
    }

    public function test_own_account_works_without_permission_and_does_not_use_the_common_limit(): void
    {
        $this->commonNumber();
        $this->connect($this->a, 'secret-A');
        $this->sendWhatsapp()->assertOk()->assertJsonPath('sent', 1);
        Http::assertSent(fn (Request $r) => $r['token'] === 'secret-A');
        $this->assertSame(0, (int) $this->a->fresh()->wa_used);
    }

    public function test_switching_off_also_stops_messages_already_waiting(): void
    {
        $this->commonNumber();
        $this->allow($this->a, 5);
        Queue::fake();
        Tenant::set($this->a->fresh());
        app(SmsService::class)->send('03001234567', 'Hello', null, 'whatsapp');
        $this->assertSame(1, (int) $this->a->fresh()->wa_used);
        $this->allow($this->a, 5, false);
        $log = SmsLog::withoutGlobalScopes()->first();
        (new DeliverMessage($log->id, $this->a->id))->handle(app(SmsService::class));
        Http::assertNothingSent();
        $this->assertSame(['blocked', 0], [$log->fresh()->status, (int) $this->a->fresh()->wa_used]);
    }

    public function test_fee_is_billed_after_the_month_and_can_be_marked_paid(): void
    {
        $this->travelTo('2027-01-10 10:00:00');
        $this->commonNumber();
        foreach ([$this->a, $this->b] as $s) {
            $s->forceFill(['created_at' => '2026-11-01'])->save();
        }
        $this->allow($this->a, 10, true, ['monthly_fee' => 500, 'rate_per_message' => 2.5]);
        $this->login($this->a);
        $this->sendWhatsapp(['03001111111', '03002222222'])->assertOk();
        $this->connect($this->b, 'secret-B');
        $this->login($this->b);
        $this->sendWhatsapp()->assertOk();
        $this->getJson('/api/platform/whatsapp')->assertForbidden();

        $this->asSuper();
        $r = collect($this->getJson('/api/platform/whatsapp')->assertOk()->json('data'))->keyBy('school.id');
        $this->assertEquals([2, 505, null], [$r[$this->a->id]['messages']['sent'], $r[$this->a->id]['so_far'], $r[$this->a->id]['bill']]);
        $this->assertEquals([0, 1, 0, true], [$r[$this->b->id]['messages']['sent'], $r[$this->b->id]['messages']['own_sent'], $r[$this->b->id]['so_far'], $r[$this->b->id]['own_account']]);

        Artisan::call('whatsapp:bills');   // December: not switched on yet, so nothing is owed
        $this->travelTo('2027-02-01 02:00:00');
        Artisan::call('whatsapp:bills');
        $this->allow($this->a, 10, true, ['monthly_fee' => 900, 'rate_per_message' => 0]);
        Artisan::call('whatsapp:bills');   // again, after a fee change
        $bills = \App\Models\WhatsappBill::where('amount', '>', 0)->get();
        $this->assertSame([[$this->a->id, '2027-01', 2, 505.0]], $bills->map(fn ($b) => [$b->school_id, $b->month, $b->sent, $b->amount])->all());

        $this->getJson('/api/platform/whatsapp?month=2027-01')->assertJsonPath('totals.total_due', 505);
        $this->putJson("/api/platform/whatsapp/bills/{$bills[0]->id}", ['paid' => true, 'note' => 'cash'])->assertOk();
        $this->getJson('/api/platform/whatsapp?month=2027-01')->assertJsonPath('totals.total_due', 0)->assertJsonPath('totals.paid', 505);
        $this->login($this->a);
        $this->putJson("/api/platform/whatsapp/bills/{$bills[0]->id}", ['paid' => false])->assertForbidden();
    }

    public function test_only_the_super_admin_can_change_the_common_number_settings(): void
    {
        $this->putJson("/api/platform/schools/{$this->a->id}/whatsapp", ['enabled' => true, 'monthly_limit' => null])->assertForbidden();
        $this->putJson("/api/platform/schools/{$this->a->id}", ['name' => 'A', 'subdomain' => 'school-a', 'wa_common' => true])->assertForbidden();
        $this->assertFalse($this->a->fresh()->wa_common);
    }

    /* ---------- templates and triggers ---------- */

    public function test_wrong_phone_number_id_or_token_is_not_saved(): void
    {
        PlatformServices::save('whatsapp', ['driver' => 'cloud', 'token' => 'platform-token', 'phone_number_id' => '111']);
        $this->asSuper();
        $save = fn (array $over = []) => $this->putJson('/api/platform/services/whatsapp', $over + ['driver' => 'cloud', 'token' => null, 'phone_number_id' => '222', 'version' => 'v25.0']);
        $saved = function () {
            PlatformServices::flush();

            return PlatformServices::get('whatsapp');
        };

        Http::fakeSequence()
            ->push(['error' => ['message' => '(#100) Tried accessing nonexisting field (display_phone_number)', 'code' => 100]], 400)
            ->push(['error' => ['message' => 'Invalid OAuth access token', 'code' => 190]], 401)
            ->push(['display_phone_number' => '+92 314 0000000', 'verified_name' => 'AAS', 'id' => '222'])
            ->push('busy', 503);

        $save()->assertJsonValidationErrors('phone_number_id');
        $save(['token' => 'new-token'])->assertJsonValidationErrors('token');
        $this->assertSame(['111', 'platform-token'], [$saved()['phone_number_id'], $saved()['token']]);

        $res = $save()->assertOk();
        $this->assertStringContainsString('+92 314 0000000', $res->json('message'));
        $this->assertStringNotContainsString('platform-token', $res->getContent());
        $this->assertSame(['222', 'platform-token'], [$saved()['phone_number_id'], $saved()['token']]);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://graph.facebook.com/v25.0/222?') && $r->hasHeader('Authorization', 'Bearer platform-token'));

        // Meta is down: the save still works and asks for a test message. Off is never checked.
        $this->assertStringContainsString('test message', $save(['phone_number_id' => '333'])->assertOk()->json('message'));
        $save(['driver' => 'log'])->assertOk();
        Http::assertSentCount(4);

        $save(['phone_number_id' => '03144893548 '.'x'])->assertJsonValidationErrors('phone_number_id');
        $save(['version' => '../me'])->assertJsonValidationErrors('version');
    }

    public function test_absent_alert_uses_the_schools_text_and_is_not_repeated(): void
    {
        $this->connect($this->a, 'secret-A');
        $this->saveTemplate('absent', 'Salam {parent_name}, {student_name} ({class_name}) {date} ko ghair hazir hai.');
        $student = $this->student($this->a, 'Ali', '03001234567');
        Http::fake(['*' => Http::response(['sent' => 'true'])]);

        $this->postJson('/api/attendance', $this->absent($student))->assertJsonPath('sms_sent', 1);
        $this->postJson('/api/attendance', $this->absent($student))->assertJsonPath('sms_sent', 0);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r['body'] === 'Salam Parent Ali, Ali Khan (Class A) '.now()->format('d-M-Y').' ko ghair hazir hai.');
    }

    public function test_values_are_not_read_as_placeholders_and_misspelled_ones_are_refused(): void
    {
        $this->putJson('/api/sms/templates', ['templates' => [['event' => 'absent', 'enabled' => true, 'body' => 'Hi {studentname}']]])->assertJsonValidationErrors('templates.0.body');
        $render = \App\Services\MessageTemplates::renderer('notice');
        $this->assertStringContainsString('{body}', $render(['title' => '{body}', 'body' => 'X'])[0]);
    }

    public function test_meta_template_gets_its_values_in_order(): void
    {
        $this->connect($this->a, 'secret-A', '555', 'cloud');
        $this->saveTemplate('absent', '{date}: {student_name}', 'student_absent');
        $student = $this->student($this->a, 'Ali', '03001234567');
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'x']]])]);
        $this->postJson('/api/attendance', $this->absent($student))->assertJsonPath('sms_sent', 1);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://graph.facebook.com/v25.0/555/messages' && $r->hasHeader('Authorization', 'Bearer secret-A')
            && $r['template']['name'] === 'student_absent'
            && array_column($r['template']['components'][0]['parameters'], 'text') === [now()->format('d-M-Y'), 'Ali Khan']);
    }

    public function test_voucher_notice_and_result_reach_the_right_parents(): void
    {
        $this->connect($this->a, 'secret-A');
        foreach (['voucher', 'notice', 'result'] as $e) {
            $this->saveTemplate($e, null);
        }
        $ali = $this->student($this->a, 'Ali', '03001234567');
        $sara = $this->student($this->a, 'Sara', '03001234567');   // same parent
        $this->student($this->b, 'Other', '03009999999');
        Tenant::set($this->a);
        $type = FeeType::create(['name' => 'Tuition', 'frequency' => 'monthly']);
        FeeStructure::create(['school_class_id' => $ali->school_class_id, 'fee_type_id' => $type->id, 'amount' => 5500]);
        Http::fake(['*' => Http::response(['sent' => 'true'])]);

        $this->postJson('/api/fee-invoices/generate', ['month' => '2027-01'])->assertOk()->assertJsonPath('created', 2);
        $this->assertSame(2, $this->sentCount('voucher'));
        $this->assertStringContainsString('PKR 5,500', SmsLog::withoutGlobalScopes()->where('event', 'voucher')->value('message'));

        $this->postJson('/api/notices', ['title' => 'Holiday', 'body' => 'Closed', 'audience' => 'all'])->assertCreated();
        $this->assertSame(1, $this->sentCount('notice'));
        $this->postJson('/api/notices', ['title' => 'Staff', 'body' => 'Meeting', 'audience' => 'teachers'])->assertCreated();
        $this->postJson('/api/notices', ['title' => 'Later', 'body' => 'Soon', 'audience' => 'parents', 'publish_date' => today()->addDay()->toDateString()])->assertCreated();
        $this->assertSame(1, $this->sentCount('notice'));

        Tenant::set($this->a);
        $exam = Exam::create(['name' => 'Mid Term', 'is_published' => false]);
        $subject = Subject::create(['name' => 'Math', 'code' => 'MTH']);
        Mark::create(['exam_id' => $exam->id, 'student_id' => $ali->id, 'subject_id' => $subject->id, 'total_marks' => 100, 'obtained_marks' => 86]);
        $this->putJson("/api/exams/{$exam->id}", ['is_published' => true])->assertOk();
        $this->putJson("/api/exams/{$exam->id}", ['description' => 'x'])->assertOk();
        $this->assertSame(1, $this->sentCount('result'));   // Sara has no marks
        $this->assertStringContainsString('86/100 (86%)', SmsLog::withoutGlobalScopes()->where('event', 'result')->value('message'));

        $this->assertSame(0, SmsLog::withoutGlobalScopes()->where('to', '923009999999')->count());

        $this->travel(1)->days();
        Artisan::call('messages:daily');
        $this->assertSame(2, $this->sentCount('notice'));   // the notice dated "tomorrow"
    }

    public function test_records_from_before_the_switch_on_never_message_anyone(): void
    {
        $this->travelTo('2027-01-05 11:00:00');
        $this->commonNumber();
        $ali = $this->student($this->a, 'Ali', '03001234567');
        foreach (['absent', 'voucher', 'reminder', 'payment', 'result', 'notice'] as $e) {
            $this->saveTemplate($e, null);
        }
        Tenant::set($this->a);
        Setting::put('notification_channel', 'whatsapp');
        $invoice = fn (string $due) => FeeInvoice::create(['student_id' => $ali->id, 'month' => substr($due, 0, 7), 'issue_date' => '2026-12-01', 'due_date' => $due,
            'subtotal' => 1000, 'total' => 1000, 'paid' => 0, 'status' => 'unpaid'])->items()->create(['description' => 'Fee', 'amount' => 1000])->invoice;
        $old = $invoice('2027-01-04');
        $oldExam = Exam::create(['name' => 'Old', 'start_date' => '2026-12-01', 'end_date' => '2026-12-10', 'is_published' => false]);
        $newExam = Exam::create(['name' => 'New', 'start_date' => '2027-01-02', 'end_date' => '2027-01-08', 'is_published' => false]);
        $subject = Subject::create(['name' => 'Math', 'code' => 'MTH']);
        foreach ([$oldExam, $newExam] as $x) {
            Mark::create(['exam_id' => $x->id, 'student_id' => $ali->id, 'subject_id' => $subject->id, 'total_marks' => 100, 'obtained_marks' => 86]);
        }
        $submit = fn ($i) => \App\Models\PaymentSubmission::create(['fee_invoice_id' => $i->id, 'student_id' => $ali->id, 'amount' => 100, 'method' => 'online', 'paid_on' => today()->toDateString(), 'status' => 'pending']);
        $oldSubmission = $submit($old);
        $this->postJson('/api/attendance', $this->absent($ali))->assertOk();   // held while the school was off
        Http::assertNothingSent();

        $this->travelTo('2027-01-06 09:00:00');
        $this->allow($this->a, null);
        $this->login($this->a);

        // Old records, worked on after the switch-on.
        $this->postJson('/api/attendance', ['date' => '2027-01-05'] + $this->absent($ali))->assertOk()->assertJsonPath('sms_sent', 0);
        $this->postJson("/api/fee-invoices/{$old->id}/payments", ['amount' => 100, 'method' => 'cash', 'paid_on' => '2027-01-05', 'notify' => true])->assertCreated();
        $this->postJson("/api/payment-submissions/{$oldSubmission->id}/approve")->assertOk();
        $custom = ['student_id' => $ali->id, 'due_date' => '2026-12-10', 'items' => [['description' => 'Fee', 'amount' => 10]]];
        $this->postJson('/api/fee-invoices', $custom + ['month' => '2026-12'])->assertCreated();
        $this->putJson("/api/exams/{$oldExam->id}", ['is_published' => true])->assertOk();
        $this->postJson('/api/notices', ['title' => 'Old', 'body' => 'x', 'audience' => 'all', 'publish_date' => '2027-01-05'])->assertCreated();
        foreach ([1, 7, 15] as $d) {   // the days on which the old invoice would be reminded
            $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-04 10:00:00')->addDays($d + ($d === 1 ? 1 : 0)));
            Artisan::call('messages:daily');
        }
        Http::assertNothingSent();

        // New events do go out.
        $this->travelTo('2027-01-20 09:00:00');
        Tenant::set($this->a->fresh());
        $new = $invoice('2027-01-19');
        $this->postJson('/api/attendance', $this->absent($ali))->assertJsonPath('sms_sent', 1);
        $this->postJson("/api/fee-invoices/{$new->id}/payments", ['amount' => 100, 'method' => 'cash'])->assertCreated();
        $this->postJson('/api/payment-submissions/'.$submit($new)->id.'/approve')->assertOk();
        $this->postJson('/api/fee-invoices', ['month' => '2027-01', 'due_date' => '2027-01-30'] + $custom)->assertCreated();
        $this->putJson("/api/exams/{$newExam->id}", ['is_published' => true])->assertOk();
        $this->postJson('/api/notices', ['title' => 'New', 'body' => 'x', 'audience' => 'all'])->assertCreated();
        Artisan::call('messages:daily');
        $this->assertSame([1, 2, 1, 1, 1, 1], array_map(fn ($e) => $this->sentCount($e), ['absent', 'payment', 'voucher', 'result', 'notice', 'reminder']));
        $this->assertStringContainsString('PKR 800', SmsLog::withoutGlobalScopes()->where('event', 'reminder')->value('message'));   // only the new invoice
    }

    public function test_an_automatic_message_stuck_for_more_than_a_day_is_not_sent(): void
    {
        $this->commonNumber();
        $this->allow($this->a, 5);
        Queue::fake();
        Tenant::set($this->a->fresh());
        app(SmsService::class)->send('03001234567', 'Absent', null, 'whatsapp', 'absent', 'absent:1');
        $this->travel(25)->hours();
        $log = SmsLog::withoutGlobalScopes()->first();
        (new DeliverMessage($log->id, $this->a->id))->handle(app(SmsService::class));
        Http::assertNothingSent();
        $this->assertSame('blocked', $log->fresh()->status);
    }

    public function test_nothing_new_is_sent_until_the_school_switches_it_on(): void
    {
        $this->connect($this->a, 'secret-A');
        $this->student($this->a, 'Ali', '03001234567');
        $this->postJson('/api/notices', ['title' => 'Holiday', 'body' => 'Closed', 'audience' => 'all'])->assertCreated();
        Artisan::call('messages:daily');
        $this->assertSame(0, SmsLog::withoutGlobalScopes()->count());
    }

    public function test_daily_overdue_reminders_are_sent_per_school_on_the_chosen_days(): void
    {
        $this->connect($this->a, 'secret-A', 'inst-A');
        $this->connect($this->b, 'secret-B', 'inst-B');
        WhatsappAccount::withoutGlobalScopes()->update(['created_at' => now()->subYear()]);
        $this->saveTemplate('reminder', null);   // school A only
        foreach ([$this->a, $this->b] as $s) {
            $st = $this->student($s, 'Ali', '03001234567');
            foreach ([7, 37] as $late) {
                FeeInvoice::create(['student_id' => $st->id, 'month' => now()->subDays($late)->format('Y-m'), 'issue_date' => today()->subDays($late + 9)->toDateString(),
                    'due_date' => today()->subDays($late)->toDateString(), 'subtotal' => 1000, 'total' => 1000, 'paid' => 0, 'status' => 'unpaid']);
            }
        }
        Tenant::set(null);
        Http::fake(['*' => Http::response(['sent' => 'true'])]);
        Artisan::call('messages:daily');
        Artisan::call('messages:daily');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r['token'] === 'secret-A' && str_contains($r['body'], 'PKR 2,000'));

        $this->travel(1)->days();   // day 8 is not in 1,7,15
        Artisan::call('messages:daily');
        Http::assertSentCount(1);
    }

    /* ---------- helpers ---------- */

    private function login(School $school, string $role = 'admin'): void
    {
        Tenant::set(null);
        $this->app['auth']->forgetGuards();
        $user = User::firstOrCreate(['email' => "$role-{$school->id}@example.test"], [
            'name' => ucfirst($role), 'password' => 'not-a-real-password', 'role' => $role, 'is_active' => true, 'school_id' => $school->id,
        ]);
        $this->withToken($user->createToken('test')->plainTextToken);
    }

    private function commonNumber(): void
    {
        PlatformServices::save('whatsapp', ['driver' => 'cloud', 'token' => 'platform', 'phone_number_id' => '1']);
        PlatformServices::flush();
        Http::fake(['*' => Http::response(['messages' => [['id' => 'x']], 'sent' => 'true'])]);
    }

    private function allow(School $school, ?int $limit, bool $on = true, array $fee = []): void
    {
        $this->asSuper();
        $this->putJson("/api/platform/schools/{$school->id}/whatsapp", ['enabled' => $on, 'monthly_limit' => $limit] + $fee)->assertOk()->assertJsonPath('balance.enabled', $on);
    }

    private function asSuper(): void
    {
        Tenant::set(null);
        $this->app['auth']->forgetGuards();
        $super = User::withoutGlobalScopes()->firstOrCreate(['role' => User::SUPER_ADMIN], ['name' => 'Super', 'email' => 'super@example.test', 'password' => 'not-a-real-password', 'is_active' => true]);
        $this->withToken($super->createToken('test')->plainTextToken);
    }

    private function sendWhatsapp(array $numbers = ['03001234567'])
    {
        return $this->postJson('/api/sms/send', ['audience' => 'custom', 'numbers' => $numbers, 'message' => 'Hi', 'channel' => 'whatsapp']);
    }

    private function account(array $over = []): array
    {
        return $over + ['is_active' => true, 'driver' => 'http', 'api_url' => 'https://gateway.example/{instance_id}/send', 'instance_id' => 'inst', 'token' => 'tok',
            'sender' => '03007654321', 'notification_channel' => 'whatsapp'];
    }

    private function connect(School $school, string $token, string $instance = 'inst', string $driver = 'http'): void
    {
        Tenant::run($school, function () use ($token, $instance, $driver) {
            $a = new WhatsappAccount(['is_active' => true, 'driver' => $driver, 'api_url' => 'https://gateway.example/{instance_id}/send', 'instance_id' => $instance]);
            $a->setPlainToken($token);
            $a->save();
            Setting::put('notification_channel', 'whatsapp');
        });
    }

    private function saveTemplate(string $event, ?string $body, ?string $meta = null): void
    {
        $this->putJson('/api/sms/templates', ['templates' => [['event' => $event, 'enabled' => true, 'body' => $body, 'meta_template' => $meta]]])->assertOk();
    }

    private function student(School $school, string $name, string $phone): Student
    {
        return Tenant::run($school, function () use ($name, $phone) {
            $class = SchoolClass::firstOrCreate(['name' => 'Class A']);
            $section = Section::firstOrCreate(['school_class_id' => $class->id, 'name' => 'A']);

            return Student::create(['admission_no' => 'ADM-'.$name, 'first_name' => $name, 'last_name' => 'Khan', 'gender' => 'male', 'school_class_id' => $class->id,
                'section_id' => $section->id, 'guardian_id' => Guardian::create(['name' => 'Parent '.$name, 'phone' => $phone])->id, 'admission_date' => '2026-04-01', 'status' => 'active']);
        });
    }

    private function absent(Student $s): array
    {
        return ['section_id' => $s->section_id, 'date' => today()->toDateString(), 'notify_absent' => true, 'records' => [['student_id' => $s->id, 'status' => 'absent']]];
    }

    private function sentCount(string $event): int
    {
        return SmsLog::withoutGlobalScopes()->where('school_id', $this->a->id)->where('event', $event)->where('status', 'sent')->count();
    }
}
