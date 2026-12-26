<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: アンケート（App\Features\Priv8Forms、/forms）。質問は JSON で一つの列に持ち（FormQuestions）、
 * 回答は一人一行（同じ人は書き直す）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_forms', function (Blueprint $table) {
            $table->id();
            // 作った人が退会しても、集まった回答は残す（だれも編集できなくなる）
            $table->foreignId('owner_id')->nullable()->constrained('members')->nullOnDelete();
            // members（ログインしたメンバー全員）／group（そのグループのメンバー）
            $table->string('scope', 16)->default('members');
            $table->foreignId('group_id')->nullable()->constrained('groups')->nullOnDelete();
            $table->string('title', 200)->default('');
            $table->text('description')->nullable();
            $table->longText('questions')->nullable();
            // draft（作った人だけ）／open（受付中）／closed（締め切り）
            $table->string('status', 16)->default('draft');
            $table->boolean('anonymous')->default(false);
            $table->boolean('allow_edit')->default(true);
            $table->boolean('show_summary')->default(false);
            $table->dateTime('closes_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index('owner_id');
            $table->index(['group_id', 'scope']);
            $table->index(['status', 'updated_at']);
        });

        Schema::create('priv8_form_responses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('form_id')->constrained('priv8_forms')->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->constrained('members')->nullOnDelete();
            // {"answers": {質問ID: 値}, "other": {質問ID: 「その他」の文}}
            $table->longText('answers');
            $table->timestamps();

            $table->unique(['form_id', 'member_id']);
            $table->index('member_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_form_responses');
        Schema::dropIfExists('priv8_forms');
    }
};
