<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: マップ（App\Features\Priv8Maps、/map）。OpenStreetMap の上に置くピン・線・面を、
 * 表示のライブラリに依らない GeoJSON（経度・緯度）で持つ。グループ・Stock のページとの関連は
 * 別の参照として持ち、変更は履歴の表に前後の値を残す。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_maps', function (Blueprint $table) {
            $table->id();
            // 作った人が退会しても、マップは残す（設定はだれも変えられなくなる）
            $table->foreignId('owner_id')->nullable()->constrained('members')->nullOnDelete();
            $table->string('title', 200)->default('');
            $table->text('description')->nullable();
            // 閲覧: members（ログインしたメンバー全員）／group（そのグループのメンバー）
            $table->string('scope', 16)->default('members');
            $table->foreignId('group_id')->nullable()->constrained('groups')->nullOnDelete();
            // 編集: owner（作った人だけ）／viewers（見られる人全員）／group（edit_group_id のメンバー）
            $table->string('edit_scope', 16)->default('viewers');
            $table->foreignId('edit_group_id')->nullable()->constrained('groups')->nullOnDelete();
            $table->decimal('center_lat', 10, 7);
            $table->decimal('center_lng', 10, 7);
            $table->unsignedTinyInteger('zoom')->default(18);
            // 背景の地図。空なら config('priv8.map.tile_url')
            $table->string('tile_url', 500)->nullable();
            $table->string('tile_attribution', 500)->nullable();
            $table->timestamps();

            $table->index('owner_id');
            $table->index('group_id');
            $table->index('edit_group_id');
        });

        Schema::create('priv8_map_layers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_id')->constrained('priv8_maps')->cascadeOnDelete();
            $table->string('name', 100);
            $table->text('description')->nullable();
            $table->string('color', 7)->default('#2563eb');
            $table->string('icon', 16)->nullable();
            // 開いたときに出しておくか
            $table->boolean('visible')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['map_id', 'position']);
        });

        Schema::create('priv8_map_features', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_id')->constrained('priv8_maps')->cascadeOnDelete();
            $table->foreignId('layer_id')->nullable()->constrained('priv8_map_layers')->nullOnDelete();
            // point／line／polygon
            $table->string('kind', 16);
            // GeoJSON の geometry（Point・LineString・Polygon、座標は [経度, 緯度]）
            $table->longText('geometry');
            $table->string('name', 200)->default('');
            // 種類（設備・トイレなど、自由な語）
            $table->string('category', 100)->nullable();
            $table->text('description')->nullable();
            // 空ならレイヤーの色
            $table->string('color', 7)->nullable();
            $table->string('icon', 16)->nullable();
            // 管理担当のグループ。そのグループのメンバーはこのオブジェクトを編集できる
            $table->foreignId('group_id')->nullable()->constrained('groups')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('members')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('members')->nullOnDelete();
            $table->timestamps();

            $table->index(['map_id', 'layer_id']);
            $table->index('layer_id');
            $table->index('group_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        // オブジェクトと Stock のページの関連（独立した参照）
        Schema::create('priv8_map_feature_docs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('feature_id')->constrained('priv8_map_features')->cascadeOnDelete();
            $table->foreignId('doc_id')->constrained('priv8_docs')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);

            $table->unique(['feature_id', 'doc_id']);
            $table->index('doc_id');
        });

        // 変更の履歴。消したオブジェクトの分も残す（target_id は参照の制約を付けない）
        Schema::create('priv8_map_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_id')->constrained('priv8_maps')->cascadeOnDelete();
            // map／layer／feature（_type と呼ばないのは、上流の morph の列と見分けるため）
            $table->string('target_kind', 16);
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('target_name', 200)->default('');
            // create／update／move／delete／image_add／image_delete
            $table->string('action', 16);
            $table->foreignId('member_id')->nullable()->constrained('members')->nullOnDelete();
            // {"before": {...}, "after": {...}}（変わった項目だけ）
            $table->longText('changes')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['map_id', 'id']);
            $table->index(['target_kind', 'target_id']);
            $table->index('member_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_map_changes');
        Schema::dropIfExists('priv8_map_feature_docs');
        Schema::dropIfExists('priv8_map_features');
        Schema::dropIfExists('priv8_map_layers');
        Schema::dropIfExists('priv8_maps');
    }
};
