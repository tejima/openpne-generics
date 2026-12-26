<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: チケット購入（App\Features\Priv8Tickets、/tickets、2026-12-23）。
 * イベント → 券種 → 注文（一回の支払い）→ チケット（一枚ずつ、番号を持つ）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_ticket_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->nullable()->constrained('members')->nullOnDelete();
            // 空ならサイト全体のイベント（サイト管理者が管理）。入っていればそのグループの管理者も管理できる
            $table->foreignId('group_id')->nullable()->constrained('groups')->nullOnDelete();
            // members（SNS のメンバー全員が買える）／group（そのグループのメンバーだけ）
            $table->string('audience', 16)->default('members');
            $table->string('title', 200)->default('');
            $table->text('description')->nullable();
            $table->string('venue', 200)->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            // draft（管理者だけ）／open（販売中）／closed（販売終了）
            $table->string('status', 16)->default('draft');
            // 一人が持てるこのイベントのチケットの枚数の上限（全券種の合計）
            $table->unsignedInteger('max_per_member')->default(4);
            // 買う前に同意してもらう項目（JSON の文字列の配列）
            $table->longText('agreements')->nullable();
            $table->text('refund_policy')->nullable();
            $table->timestamps();

            $table->index(['status', 'starts_at']);
            $table->index('group_id');
            $table->index('owner_id');
        });

        Schema::create('priv8_ticket_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('priv8_ticket_events')->cascadeOnDelete();
            $table->string('name', 100);
            $table->text('description')->nullable();
            // 円。0 は無料（申し込みだけ）
            $table->unsignedInteger('price')->default(0);
            // 発売数。空なら上限なし
            $table->unsignedInteger('capacity')->nullable();
            // 一回の注文で買える枚数の上限。空ならイベントの上限まで
            $table->unsignedInteger('max_per_order')->nullable();
            $table->dateTime('sales_starts_at')->nullable();
            $table->dateTime('sales_ends_at')->nullable();
            // 入場券か（駐車券などの付帯券は false。入場券を持たない人は付帯券だけ買えない）
            $table->boolean('admission')->default(true);
            $table->boolean('hidden')->default(false);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();

            $table->index(['event_id', 'sort']);
        });

        Schema::create('priv8_ticket_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('priv8_ticket_events')->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->constrained('members')->nullOnDelete();
            // pending（決済待ち。在庫は押さえる）／paid／failed／canceled／refunded
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('amount')->default(0);
            $table->string('payjp_charge_id', 64)->nullable();
            $table->string('failure', 200)->nullable();
            // Pay.jp に支払いを頼んだ時刻。決済の途中で落ちた注文の後始末（ReleaseStaleTicketOrders）が、
            // Pay.jp に問い合わせるかどうかをこれで分ける
            $table->dateTime('charge_attempted_at')->nullable();
            // 申込者の名前・連絡先・同意した項目（{"name":…, "email":…, "agreed":[…]}）
            $table->longText('details')->nullable();
            $table->dateTime('paid_at')->nullable();
            // 払い戻し（RefundTicketOrder）。だれがいつ、なぜ
            $table->dateTime('refunded_at')->nullable();
            $table->foreignId('refunded_by')->nullable()->constrained('members')->nullOnDelete();
            $table->string('refund_reason', 200)->nullable();
            $table->timestamps();

            $table->index(['member_id', 'event_id']);
            $table->index(['event_id', 'status']);
            $table->index(['status', 'created_at']);
            $table->index('refunded_by');
        });

        Schema::create('priv8_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('priv8_ticket_orders')->cascadeOnDelete();
            $table->foreignId('event_id')->constrained('priv8_ticket_events')->cascadeOnDelete();
            $table->foreignId('ticket_type_id')->constrained('priv8_ticket_types')->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->constrained('members')->nullOnDelete();
            // 入口で読む番号（QR の中身もこれ）
            $table->string('code', 16)->unique();
            $table->string('attendee_name', 100)->nullable();
            $table->unsignedInteger('price')->default(0);
            // reserved（決済待ち）／valid／canceled
            $table->string('status', 16)->default('reserved');
            $table->dateTime('checked_in_at')->nullable();
            $table->timestamps();

            $table->index(['ticket_type_id', 'status']);
            $table->index(['member_id', 'event_id']);
            $table->index(['order_id', 'status']);
            $table->index(['event_id', 'status']);
        });

        // 譲渡（メンバーからメンバーへ。受け取る側が承諾したら持ち主が替わる。TicketTransfers）
        Schema::create('priv8_ticket_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('priv8_tickets')->cascadeOnDelete();
            $table->foreignId('from_member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->foreignId('to_member_id')->nullable()->constrained('members')->nullOnDelete();
            // pending／accepted／declined／canceled（渡す側が取り消した、チケットが使えなくなった）
            $table->string('status', 16)->default('pending');
            $table->dateTime('responded_at')->nullable();
            $table->timestamps();

            $table->index(['ticket_id', 'status']);
            $table->index(['to_member_id', 'status']);
            $table->index(['from_member_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_ticket_transfers');
        Schema::dropIfExists('priv8_tickets');
        Schema::dropIfExists('priv8_ticket_orders');
        Schema::dropIfExists('priv8_ticket_types');
        Schema::dropIfExists('priv8_ticket_events');
    }
};
