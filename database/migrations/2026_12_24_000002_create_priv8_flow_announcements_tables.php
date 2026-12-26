<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: Flow のお知らせ（App\Features\Priv8Flow\FlowAnnouncements、flow-announcements-proto、試作）。
 * - priv8_flow_announcements: お知らせにした書き込み（message_id）と、全員のグループへの写し（copy_message_id）。recipients は出した時に届けた人数
 * - priv8_flow_announcement_reads: 読んだ人（読むまで上の帯に残す）
 * - priv8_flow_announcement_mail_offs: お知らせのメールを止めた人（既定は受け取る）
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_flow_announcements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->index()->constrained('groups')->cascadeOnDelete();
            $table->foreignId('message_id')->unique()->constrained('group_messages')->cascadeOnDelete();
            $table->foreignId('copy_message_id')->nullable()->index()->constrained('group_messages')->nullOnDelete();
            $table->foreignId('member_id')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->string('title', 120);
            $table->unsignedInteger('recipients')->default(0);
            $table->timestamps();
            $table->index('created_at');
        });

        Schema::create('priv8_flow_announcement_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('announcement_id')->constrained('priv8_flow_announcements')->cascadeOnDelete();
            $table->foreignId('member_id')->index()->constrained('members')->cascadeOnDelete();
            $table->dateTime('read_at');
            $table->unique(['announcement_id', 'member_id']);
        });

        Schema::create('priv8_flow_announcement_mail_offs', function (Blueprint $table) {
            $table->foreignId('member_id')->primary()->constrained('members')->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_flow_announcement_mail_offs');
        Schema::dropIfExists('priv8_flow_announcement_reads');
        Schema::dropIfExists('priv8_flow_announcements');
    }
};
