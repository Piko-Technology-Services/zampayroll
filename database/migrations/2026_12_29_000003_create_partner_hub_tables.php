<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Partner hub: the public training library (/partners/training) and events
 * (/partners/events), managed by ZamPayroll admins.
 *
 * Everything here lives in the central (landlord) database.
 *
 *   hub_categories     training categories, in order
 *   hub_materials      videos, documents, slides, articles and links
 *   hub_files          a material's files: main document, captions, attachments
 *   hub_comments       public comments (approved by an admin before they show)
 *   hub_events         online training, meetings, webinars, workshops
 *   hub_registrations  who registered for an event (and later, who attended)
 *   hub_subscribers    people who get emails about new posts and events
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hub_categories')) {
            Schema::create('hub_categories', function (Blueprint $table) {
                $table->id();
                $table->string('name', 80);
                $table->string('slug', 90)->unique();
                $table->unsignedInteger('sort')->default(0);
                $table->timestamps();
            });

            $now = now();
            $rows = [];
            foreach (['Getting started', 'The system', 'Approaching companies', 'Onboarding clients', 'Opening a case', 'Conditions of work', 'Recordings'] as $i => $name) {
                $rows[] = ['name' => $name, 'slug' => \Illuminate\Support\Str::slug($name), 'sort' => ($i + 1) * 10, 'created_at' => $now, 'updated_at' => $now];
            }
            DB::table('hub_categories')->insert($rows);
        }

        if (! Schema::hasTable('hub_materials')) {
            Schema::create('hub_materials', function (Blueprint $table) {
                $table->id();
                $table->foreignId('category_id')->nullable()->constrained('hub_categories')->nullOnDelete();
                $table->string('kind', 20);                  // video_file | video_link | document | slides | article | link
                $table->string('title', 200);
                $table->string('slug', 220)->unique();
                $table->string('summary', 300)->nullable();
                $table->longText('body')->nullable();        // description, or the article itself (Markdown)
                $table->string('video_path')->nullable();    // uploaded video, private disk
                $table->string('video_mime', 80)->nullable();
                $table->unsignedBigInteger('video_size')->nullable();
                $table->string('url', 500)->nullable();      // YouTube/Vimeo link, or web link
                $table->string('cover_path')->nullable();
                $table->string('duration', 20)->nullable();  // e.g. 18:40
                $table->text('chapters')->nullable();        // one per line: "2:15 Signing up a company"
                $table->string('tags', 300)->nullable();
                $table->string('status', 20)->default('draft');   // draft | published (published_at in the future = scheduled)
                $table->timestamp('published_at')->nullable();
                $table->boolean('pinned')->default(false);
                $table->integer('sort')->default(0);
                $table->boolean('allow_comments')->default(true);
                $table->boolean('allow_downloads')->default(true);
                $table->boolean('notify_email')->default(false);
                $table->timestamp('notified_at')->nullable();
                $table->unsignedInteger('views')->default(0);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->index(['status', 'published_at']);
            });
        }

        if (! Schema::hasTable('hub_files')) {
            Schema::create('hub_files', function (Blueprint $table) {
                $table->id();
                $table->foreignId('material_id')->constrained('hub_materials')->cascadeOnDelete();
                $table->string('role', 20);                  // main | caption | attachment
                $table->string('label', 120)->nullable();    // caption language, or file title
                $table->string('lang', 12)->nullable();      // caption language code (en, bem, nya…)
                $table->boolean('is_default')->default(false);
                $table->string('path');
                $table->string('original_name');
                $table->string('mime', 120)->nullable();
                $table->unsignedBigInteger('size')->default(0);
                $table->unsignedInteger('downloads')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('hub_comments')) {
            Schema::create('hub_comments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('material_id')->constrained('hub_materials')->cascadeOnDelete();
                $table->foreignId('parent_id')->nullable()->constrained('hub_comments')->cascadeOnDelete();
                $table->string('name', 80);
                $table->string('email', 190)->nullable();
                $table->text('body');
                $table->string('status', 20)->default('pending');  // pending | approved | hidden
                $table->boolean('is_team')->default(false);
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('ip', 45)->nullable();
                $table->timestamps();
                $table->index(['material_id', 'status']);
            });
        }

        if (! Schema::hasTable('hub_events')) {
            Schema::create('hub_events', function (Blueprint $table) {
                $table->id();
                $table->string('title', 200);
                $table->string('slug', 220)->unique();
                $table->string('type', 30);                  // online_training | in_person | webinar | workshop
                $table->timestamp('starts_at');              // stored in UTC
                $table->timestamp('ends_at')->nullable();
                $table->string('location', 255)->nullable(); // venue, or "Google Meet"
                $table->string('join_url', 500)->nullable(); // meeting link (shown publicly)
                $table->unsignedInteger('capacity')->nullable();
                $table->string('summary', 300)->nullable();
                $table->longText('description')->nullable();
                $table->string('status', 20)->default('draft');   // draft | published | cancelled
                $table->foreignId('recording_material_id')->nullable()->constrained('hub_materials')->nullOnDelete();
                $table->boolean('remind_day')->default(true);
                $table->boolean('remind_hour')->default(true);
                $table->boolean('notify_email')->default(false);
                $table->timestamp('notified_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->index(['status', 'starts_at']);
            });
        }

        if (! Schema::hasTable('hub_registrations')) {
            Schema::create('hub_registrations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('event_id')->constrained('hub_events')->cascadeOnDelete();
                $table->string('name', 120);
                $table->string('email', 190);
                $table->string('phone', 40)->nullable();
                $table->string('partner_code', 20)->nullable();
                $table->unsignedBigInteger('partner_id')->nullable();
                $table->boolean('reminders')->default(true);
                $table->boolean('attended')->default(false);
                $table->timestamp('day_reminded_at')->nullable();
                $table->timestamp('hour_reminded_at')->nullable();
                $table->string('token', 64)->unique();
                $table->timestamps();
                $table->unique(['event_id', 'email']);
            });
        }

        if (! Schema::hasTable('hub_subscribers')) {
            Schema::create('hub_subscribers', function (Blueprint $table) {
                $table->id();
                $table->string('email', 190)->unique();
                $table->string('name', 120)->nullable();
                $table->string('phone', 40)->nullable();     // for WhatsApp, once connected
                $table->string('source', 20)->default('form');    // form | partner | event
                $table->string('token', 64)->unique();
                $table->timestamp('unsubscribed_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hub_subscribers');
        Schema::dropIfExists('hub_registrations');
        Schema::dropIfExists('hub_events');
        Schema::dropIfExists('hub_comments');
        Schema::dropIfExists('hub_files');
        Schema::dropIfExists('hub_materials');
        Schema::dropIfExists('hub_categories');
    }
};
