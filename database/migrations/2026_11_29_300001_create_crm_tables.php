<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Email CRM (App\Models\Crm): contacts, tags, lists/segments, campaigns, per-contact sends and provider events.
 * Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_contacts', function (Blueprint $t) {
            $t->id();
            $t->string('email')->unique();               // always lowercase
            $t->string('first_name', 120)->nullable();
            $t->string('last_name', 120)->nullable();
            $t->string('status', 16)->default('pending')->index(); // subscribed|unsubscribed|bounced|complained|pending
            $t->string('source', 64)->nullable()->index();
            $t->timestamp('consent_at')->nullable();
            $t->string('unsubscribe_token', 64)->unique();
            $t->string('confirm_token', 64)->nullable()->unique();
            $t->timestamp('confirm_sent_at')->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamp('unsubscribed_at')->nullable();
            $t->string('last_event', 32)->nullable();
            $t->timestamp('last_event_at')->nullable();
            $t->json('meta')->nullable();
            $t->timestamps();
        });

        Schema::create('crm_tags', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120)->unique();
            $t->timestamps();
        });

        Schema::create('crm_contact_tag', function (Blueprint $t) {
            $t->foreignId('contact_id')->constrained('crm_contacts')->cascadeOnDelete();
            $t->foreignId('tag_id')->constrained('crm_tags')->cascadeOnDelete();
            $t->primary(['contact_id', 'tag_id']);
            $t->index('tag_id');
        });

        Schema::create('crm_lists', function (Blueprint $t) {
            $t->id();
            $t->string('name', 160);
            $t->string('type', 16)->default('static');   // static | segment
            $t->text('description')->nullable();
            $t->json('filters')->nullable();             // segment: {tags_any:[ids], tags_none:[ids], sources:[..], created_after}
            $t->timestamps();
        });

        Schema::create('crm_contact_list', function (Blueprint $t) {
            $t->foreignId('contact_id')->constrained('crm_contacts')->cascadeOnDelete();
            $t->foreignId('list_id')->constrained('crm_lists')->cascadeOnDelete();
            $t->primary(['contact_id', 'list_id']);
            $t->index('list_id');
        });

        Schema::create('crm_campaigns', function (Blueprint $t) {
            $t->id();
            $t->string('name', 160);
            $t->string('subject', 250);
            $t->string('preheader', 250)->nullable();
            $t->string('from_name', 120)->nullable();
            $t->string('from_address', 190)->nullable();
            $t->string('reply_to', 190)->nullable();
            $t->longText('html')->nullable();
            $t->longText('text')->nullable();
            $t->foreignId('list_id')->nullable()->constrained('crm_lists')->nullOnDelete();
            $t->string('status', 16)->default('draft')->index(); // draft|scheduled|sending|sent|paused|cancelled
            $t->timestamp('scheduled_at')->nullable()->index();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamp('last_batch_at')->nullable();
            $t->unsignedInteger('rate_per_hour')->nullable();
            $t->boolean('breaker_enabled')->default(true);
            $t->string('paused_reason', 250)->nullable();
            $t->unsignedInteger('recipients_count')->default(0);
            $t->timestamps();
        });

        Schema::create('crm_sends', function (Blueprint $t) {
            $t->id();
            $t->foreignId('campaign_id')->constrained('crm_campaigns')->cascadeOnDelete();
            $t->foreignId('contact_id')->constrained('crm_contacts')->cascadeOnDelete();
            $t->string('email');
            $t->string('status', 16)->default('pending'); // pending|queued|sent|delivered|bounced|complained|suppressed|failed|skipped|cancelled
            $t->string('batch_key', 64)->nullable()->index();
            $t->string('resend_id', 64)->nullable()->unique();
            $t->string('error', 250)->nullable();
            $t->timestamp('queued_at')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamp('delayed_at')->nullable();
            $t->timestamp('bounced_at')->nullable();
            $t->timestamp('complained_at')->nullable();
            $t->timestamp('opened_at')->nullable();
            $t->timestamp('clicked_at')->nullable();
            $t->timestamps();
            $t->unique(['campaign_id', 'contact_id']);
            $t->index(['campaign_id', 'status']);
        });

        Schema::create('crm_events', function (Blueprint $t) {
            $t->id();
            $t->string('provider_id', 100)->nullable()->unique(); // svix-id (webhook retries are deduplicated)
            $t->string('type', 40)->index();
            $t->string('resend_id', 64)->nullable()->index();
            $t->foreignId('send_id')->nullable()->constrained('crm_sends')->nullOnDelete();
            $t->foreignId('contact_id')->nullable()->constrained('crm_contacts')->nullOnDelete();
            $t->json('data')->nullable();
            $t->timestamp('occurred_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['crm_events', 'crm_sends', 'crm_campaigns', 'crm_contact_list', 'crm_lists', 'crm_contact_tag', 'crm_tags', 'crm_contacts'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
