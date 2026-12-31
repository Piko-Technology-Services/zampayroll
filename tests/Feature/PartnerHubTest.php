<?php

namespace Tests\Feature;

use App\Mail\HubMail;
use App\Models\Hub\HubComment;
use App\Models\Hub\HubEvent;
use App\Models\Hub\HubMaterial;
use App\Models\Hub\HubSubscriber;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Partner hub: public training (/partners/training) and events (/partners/events),
 * managed in the admin console. Everything created here is titled HUBTEST and removed afterwards.
 */
class PartnerHubTest extends TestCase
{
    private const HOST = 'http://localhost';

    protected function setUp(): void
    {
        parent::setUp();
        Tenancy::reset();
        DB::setDefaultConnection('mysql');
        Mail::fake();
        Storage::fake(config('hub.disk'));
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

        $this->beforeApplicationDestroyed(function () {
            Carbon::setTestNow();
            HubMaterial::query()->where('title', 'like', 'HUBTEST%')->get()->each->delete();
            HubEvent::query()->where('title', 'like', 'HUBTEST%')->get()->each->delete();
            HubSubscriber::query()->where('email', 'like', '%@hubtest.zm')->delete();
        });
    }

    private function admin(): User
    {
        return User::firstOrCreate(['email' => 'ops.hub@zampayroll.com'], [
            'name' => 'Ops Hub', 'password' => bcrypt('opsPass123'), 'role' => 'platform_admin', 'company_id' => null, 'email_verified_at' => now(),
        ]);
    }

    private function asGuest(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    private function material(array $data): HubMaterial
    {
        $this->actingAs($this->admin())
            ->post(self::HOST . '/platform/partner-hub/materials', $data + ['publish' => 'now', 'allow_comments' => 1, 'allow_downloads' => 1])
            ->assertRedirect()->assertSessionHasNoErrors();

        return HubMaterial::query()->where('title', $data['title'])->latest('id')->firstOrFail();
    }

    public function test_only_live_materials_are_public_and_admins_can_preview(): void
    {
        $link = $this->material(['kind' => 'link', 'title' => 'HUBTEST Partner terms', 'summary' => 'How commission works.', 'url' => 'https://example.com/terms']);
        $draft = $this->material(['kind' => 'article', 'title' => 'HUBTEST Draft article', 'body' => 'Not yet.', 'publish' => 'draft']);
        $later = $this->material(['kind' => 'article', 'title' => 'HUBTEST Later article', 'body' => '## Soon', 'publish' => 'schedule',
            'publish_at' => now(config('hub.timezone'))->addDays(3)->format('Y-m-d\TH:i')]);

        $this->assertTrue($link->isLive());
        $this->assertSame('draft', $draft->state());
        $this->assertSame('scheduled', $later->state());

        // Bad YouTube link is refused
        $this->actingAs($this->admin())->post(self::HOST . '/platform/partner-hub/materials', ['kind' => 'video_link', 'title' => 'HUBTEST Bad link', 'url' => 'https://example.com/x', 'publish' => 'now'])
            ->assertSessionHasErrors('url');
        $this->material(['kind' => 'video_link', 'title' => 'HUBTEST YouTube tour', 'url' => 'https://youtu.be/dQw4w9WgXcQ', 'chapters' => "0:00 Start\n2:15 Sign up"]);

        // Admin list
        $this->get(self::HOST . '/platform/partner-hub')->assertOk()->assertSee('HUBTEST Partner terms')->assertSee('Scheduled');

        $this->asGuest();
        $this->get(self::HOST . '/partners/training')->assertOk()
            ->assertSee('HUBTEST Partner terms')->assertSee('HUBTEST YouTube tour')
            ->assertDontSee('HUBTEST Draft article')->assertDontSee('HUBTEST Later article');
        $this->get(self::HOST . '/partners/training?q=commission')->assertOk()->assertSee('HUBTEST Partner terms')->assertDontSee('HUBTEST YouTube tour');
        $this->get(self::HOST . '/partners/training/' . $draft->slug)->assertNotFound();
        $this->get(self::HOST . '/partners/training/' . $link->slug)->assertOk()->assertSee('example.com');
        $yt = HubMaterial::where('title', 'HUBTEST YouTube tour')->first();
        $this->get(self::HOST . '/partners/training/' . $yt->slug)->assertOk()->assertSee('youtube-nocookie.com/embed/dQw4w9WgXcQ', false)->assertSee('Sign up');
        $this->assertSame(1, $link->fresh()->views);

        // Admin can preview a draft
        $this->actingAs($this->admin())->get(self::HOST . '/partners/training/' . $draft->slug)->assertOk()->assertSee('Preview');

        // Scheduled time passes → live
        Carbon::setTestNow(now()->addDays(4));
        $this->asGuest();
        $this->get(self::HOST . '/partners/training')->assertSee('HUBTEST Later article');
    }

    public function test_video_upload_with_captions_and_downloads(): void
    {
        $m = $this->material([
            'kind' => 'video_file', 'title' => 'HUBTEST Video tour', 'duration' => '18:40',
            'video' => UploadedFile::fake()->create('tour.mp4', 800, 'video/mp4'),
            'captions' => [UploadedFile::fake()->createWithContent('tour.srt', "1\n00:00:01,000 --> 00:00:03,500\nWelcome to ZamPayroll\n")],
            'caption_lang' => ['en'],
            'attachments' => [UploadedFile::fake()->create('slides.pdf', 120, 'application/pdf')],
        ]);

        $this->assertNotNull($m->video_path);
        Storage::disk(config('hub.disk'))->assertExists($m->video_path);
        $cap = $m->captions()->first();
        $this->assertSame('English', $cap->label);
        $this->assertTrue($cap->is_default);
        $vtt = Storage::disk(config('hub.disk'))->get($cap->path);
        $this->assertStringStartsWith('WEBVTT', $vtt);
        $this->assertStringContainsString('00:00:01.000 --> 00:00:03.500', $vtt);
        $this->assertSame(1, $m->attachments()->count());

        // A video is required for a new video item
        $this->post(self::HOST . '/platform/partner-hub/materials', ['kind' => 'video_file', 'title' => 'HUBTEST No file', 'publish' => 'now'])->assertSessionHasErrors('video');

        $this->asGuest();
        $this->get(self::HOST . '/partners/training/' . $m->slug)->assertOk()
            ->assertSee('<track kind="captions"', false)->assertSee('Captions in English')->assertSee('slides')->assertSee('18:40');
        $this->get(self::HOST . '/partners/training/' . $m->slug . '/video')->assertOk();
        $this->get(self::HOST . '/partners/files/' . $cap->id)->assertOk()->assertHeader('Content-Type', 'text/vtt; charset=utf-8');
        $this->get(self::HOST . '/partners/files/' . $m->attachments()->first()->id . '?download=1')->assertOk();

        // Downloads switched off → attachment is hidden and refused
        $this->actingAs($this->admin())->put(self::HOST . '/platform/partner-hub/materials/' . $m->id, ['kind' => 'video_file', 'title' => $m->title, 'publish' => 'now', 'allow_comments' => 1])->assertSessionHasNoErrors();
        $this->asGuest();
        $this->get(self::HOST . '/partners/files/' . $m->attachments()->first()->id)->assertNotFound();
    }

    public function test_comments_show_only_after_approval(): void
    {
        $m = $this->material(['kind' => 'article', 'title' => 'HUBTEST Opening a case', 'body' => 'When to open a case.']);
        $this->asGuest();

        $this->post(self::HOST . '/partners/training/' . $m->slug . '/comments', ['name' => 'Mwila B.', 'email' => 'mwila@hubtest.zm', 'body' => 'Can branches run separately?'])
            ->assertRedirect()->assertSessionHas('hub_ok');
        $this->post(self::HOST . '/partners/training/' . $m->slug . '/comments', ['name' => 'Bot', 'email' => 'bot@hubtest.zm', 'body' => 'spam', 'website' => 'x']);
        $this->assertSame(1, $m->comments()->count());
        $c = $m->comments()->first();
        $this->assertSame('pending', $c->status);
        $this->get(self::HOST . '/partners/training/' . $m->slug)->assertDontSee('Can branches run separately?');

        $this->actingAs($this->admin())->get(self::HOST . '/platform/partner-hub/comments')->assertOk()->assertSee('Can branches run separately?');
        $this->post(self::HOST . '/platform/partner-hub/comments/' . $c->id, ['action' => 'reply', 'reply' => 'Yes, use departments.'])->assertSessionHas('success');
        $this->assertSame('approved', $c->fresh()->status);
        $this->assertTrue(HubComment::where('parent_id', $c->id)->where('is_team', true)->exists());

        $this->asGuest();
        $this->get(self::HOST . '/partners/training/' . $m->slug)->assertSee('Can branches run separately?')->assertSee('Yes, use departments.')->assertSee('ZAMPAYROLL TEAM');
    }

    public function test_event_registration_calendar_reminders_and_cancelling(): void
    {
        $tz = config('hub.timezone');
        $start = now($tz)->addDays(3)->setTime(19, 0);
        $this->actingAs($this->admin())->post(self::HOST . '/platform/partner-hub/events', [
            'title' => 'HUBTEST Onboarding your first client', 'type' => 'online_training',
            'date' => $start->format('Y-m-d'), 'start_time' => '19:00', 'end_time' => '20:00',
            'location' => 'Google Meet', 'join_url' => 'https://meet.google.com/abc-defg-hij', 'capacity' => 1,
            'status' => 'published', 'remind_day' => 1, 'remind_hour' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $e = HubEvent::where('title', 'HUBTEST Onboarding your first client')->firstOrFail();
        $this->assertTrue($e->starts_at->eq($start->copy()->utc()));

        $this->asGuest();
        $this->get(self::HOST . '/partners/events')->assertOk()->assertSee('HUBTEST Onboarding your first client')->assertSee('1 place left');
        $this->get(self::HOST . '/partners/events/' . $e->slug)->assertOk()->assertSee('meet.google.com/abc-defg-hij')->assertSee('19:00–20:00');

        $this->post(self::HOST . '/partners/events/' . $e->slug . '/register', ['name' => 'Chanda Mwila', 'email' => 'Chanda@hubtest.zm', 'phone' => '0977000111', 'reminders' => 1])
            ->assertRedirect()->assertSessionHas('hub_ok');
        Mail::assertSent(HubMail::class, fn (HubMail $m) => $m->hasTo('chanda@hubtest.zm') && str_starts_with($m->hubMessage->subject, 'You\'re registered'));
        $this->post(self::HOST . '/partners/events/' . $e->slug . '/register', ['name' => 'Chanda Mwila', 'email' => 'chanda@hubtest.zm'])->assertSessionHas('hub_ok');
        $this->post(self::HOST . '/partners/events/' . $e->slug . '/register', ['name' => 'Second', 'email' => 'second@hubtest.zm'])->assertSessionHas('hub_err');
        $this->assertSame(1, $e->registrations()->count());

        $ics = $this->get(self::HOST . '/partners/events/' . $e->slug . '/calendar.ics')->assertOk();
        $this->assertStringContainsString('BEGIN:VEVENT', $ics->getContent());
        $this->assertStringContainsString('DTSTART:' . $start->copy()->utc()->format('Ymd\THis\Z'), $ics->getContent());

        // Reminders: once a day before, once an hour before
        Carbon::setTestNow($e->starts_at->copy()->subHours(20));
        $this->artisan('hub:tick')->assertSuccessful();
        Mail::assertSent(HubMail::class, fn (HubMail $m) => str_starts_with($m->hubMessage->subject, 'Tomorrow:'));
        Carbon::setTestNow($e->starts_at->copy()->subMinutes(50));
        $this->artisan('hub:tick')->assertSuccessful();
        $this->artisan('hub:tick')->assertSuccessful();
        $this->assertCount(1, Mail::sent(HubMail::class, fn (HubMail $m) => str_starts_with($m->hubMessage->subject, 'Starting in 1 hour')));
        Carbon::setTestNow();

        // Admin: registrations, attendance, cancel
        $reg = $e->registrations()->first();
        $this->actingAs($this->admin())->get(self::HOST . '/platform/partner-hub/events/' . $e->slug . '/edit')->assertOk()->assertSee('chanda@hubtest.zm');
        $this->post(self::HOST . '/platform/partner-hub/events/' . $e->slug . '/attendance', ['attended' => [$reg->id]])->assertSessionHas('success');
        $this->assertTrue($reg->fresh()->attended);
        $this->get(self::HOST . '/platform/partner-hub/events/' . $e->slug . '/registrations.csv')->assertOk()->assertSee('chanda@hubtest.zm');
        $this->post(self::HOST . '/platform/partner-hub/events/' . $e->slug . '/cancel', ['tell_registrations' => 1])->assertSessionHas('success');
        $this->assertSame('cancelled', $e->fresh()->status);
        Mail::assertSent(HubMail::class, fn (HubMail $m) => str_starts_with($m->hubMessage->subject, 'Cancelled:'));
    }

    public function test_announcements_go_out_once_and_people_can_unsubscribe(): void
    {
        $this->post(self::HOST . '/partners/subscribe', ['email' => 'reader@hubtest.zm'])->assertRedirect()->assertSessionHas('hub_ok');
        $sub = HubSubscriber::where('email', 'reader@hubtest.zm')->firstOrFail();

        $m = $this->material(['kind' => 'link', 'title' => 'HUBTEST Pitch deck link', 'url' => 'https://example.com/deck', 'notify_email' => 1]);
        Mail::assertNotSent(HubMail::class, fn (HubMail $x) => $x->hasTo('reader@hubtest.zm'));   // sent by the scheduled run, not the save

        $this->artisan('hub:tick')->assertSuccessful();
        $this->artisan('hub:tick')->assertSuccessful();
        $this->assertCount(1, Mail::sent(HubMail::class, fn (HubMail $x) => $x->hasTo('reader@hubtest.zm') && $x->recipient->unsubscribeUrl === route('hub.unsubscribe', $sub->token)));
        $this->assertNotNull($m->fresh()->notified_at);

        $this->asGuest();
        $this->get(self::HOST . '/partners/unsubscribe/' . $sub->token)->assertRedirect(route('hub.training'));
        $this->assertNotNull($sub->fresh()->unsubscribed_at);

        // Not an admin: the admin pages don't exist for them
        $this->get(self::HOST . '/platform/partner-hub')->assertRedirect();
        $staff = User::where('email', 'admin@pikozm.com')->first();
        $this->actingAs($staff)->get(self::HOST . '/platform/partner-hub')->assertNotFound();
    }
}
