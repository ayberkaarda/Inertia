<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Olu board katmanini (Trello hiyerarsisi) depodan dusurur.
 *
 * NEDEN OLU: `86b9c0a` (deponun ilk kod commit'i) `workspaces`, `boards`,
 * `lists`, `board_user` tablolarini ve uc modeli birlikte getirdi; ayni
 * commit'te HICBIR board controller'i, board rotasi veya board sayfasi yok.
 * `git log -S"BoardController"` bugune kadar tek bir eslesme vermedi.
 * `routes/web.php`'de board/list adi gecen tek satir yok. Sprint modeli iki ay
 * sonra bu hiyerarsinin ustune civatalandi ve gercek is akisi orada yurudu.
 *
 * Olcum (dusurmeden once, canli gelistirme veritabaninda):
 *   workspaces=1  boards=1  lists=1  board_user=0
 *   cards.list_id distinct -> [1]
 * Yani `cards.list_id` HICBIR ZAMAN ayirt edici bir deger tasimadi: her kart
 * ayni sabit listeye (id=1) yaziliyordu. Kolonun tasidigi bilgi sifir.
 *
 * BIRLIKTE DUSEN GERCEK HATA KAYNAGI: CreateSprintTaskAction sprint gorevlerini
 * `lists.id = 1`'e yaziyordu; o satir yoksa sprint gorevi HIC acilamiyordu.
 * Sabit de, etrafindaki fail-fast korumasi da bu migration'la gereksizlesti.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Once FK: `lists` tablosu, `cards.list_id` ona bagliyken dusurulemez.
        // dropConstrainedForeignId() sirayi dogru kuruyor (dropForeign ->
        // dropColumn) ve `cards_list_id_foreign` index'ini de kolonla birlikte
        // goturuyor.
        Schema::table('cards', function (Blueprint $table) {
            $table->dropConstrainedForeignId('list_id');
        });

        // Bagimlilik sirasinin TERSI: yaprakdan koke.
        Schema::dropIfExists('board_user');
        Schema::dropIfExists('lists');
        Schema::dropIfExists('boards');
        Schema::dropIfExists('workspaces');
    }

    /**
     * Semayi birebir geri kurar. Kolon tipleri ve FK davranislari orijinal
     * migration'lardan kopyalandi:
     *   2025_02_16_120000_create_workspaces_table
     *   2026_02_16_174918_create_boards_table
     *   2026_02_16_175334_create_board_lists_table
     *   2026_02_16_175730_create_board_user_table
     *   2026_02_16_175528_create_cards_table  (list_id FK'si)
     *
     * `cards.list_id` NOT NULL bir FK idi. Geri donuste elde kart varsa o
     * kartlarin isaret edebilecegi bir ebeveyn ZORUNLU; yoksa NOT NULL FK
     * kurulamaz. Bu yuzden down(), YALNIZCA kart varsa, bir onarim zinciri
     * (workspace -> board -> list) yaratip butun kartlari ona baglar. Bu
     * uydurulmus bir satirdir ve oyle oldugu biliniyor: kartlarin gercek
     * listesi zaten hicbir zaman var olmadi (hepsi tek sabit id'deydi).
     * Kart yoksa hicbir satir uydurulmaz.
     */
    public function down(): void
    {
        Schema::create('workspaces', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            // URL'de gorunmesi icin (orn: /my-team)
            $table->string('slug')->unique();
            $table->foreignId('owner_id')->constrained('users')->onDelete('cascade');
            $table->timestamps();
        });

        Schema::create('boards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->onDelete('cascade');
            $table->string('title');
            $table->string('color')->default('#ffffff'); // Pano arka plani icin
            $table->timestamps();
        });

        Schema::create('lists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('board_id')->constrained()->onDelete('cascade');
            $table->string('title');
            $table->integer('position')->default(0); // Surukle-birak sirasi
            $table->timestamps();
        });

        Schema::create('board_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('board_id')->constrained()->onDelete('cascade');
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->enum('role', ['admin', 'editor', 'viewer'])->default('viewer');
            $table->timestamps();
        });

        // 1. Kolon once NULLABLE aciliyor: mevcut kartlarin dolduracak degeri yok.
        Schema::table('cards', function (Blueprint $table) {
            $table->unsignedBigInteger('list_id')->nullable()->after('id');
        });

        // 2. Kart varsa onarim zinciri kurulup geriye dolduruluyor.
        if (DB::table('cards')->exists()) {
            $ownerId = DB::table('users')->orderBy('id')->value('id');

            if ($ownerId === null) {
                $ownerId = DB::table('users')->insertGetId([
                    'name' => 'Restored Owner',
                    'email' => 'restored-owner@example.invalid',
                    'password' => '',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $workspaceId = DB::table('workspaces')->insertGetId([
                'name' => 'Restored Workspace',
                'slug' => 'restored-workspace',
                'owner_id' => $ownerId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $boardId = DB::table('boards')->insertGetId([
                'workspace_id' => $workspaceId,
                'title' => 'Restored Board',
                'color' => '#ffffff',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $listId = DB::table('lists')->insertGetId([
                'board_id' => $boardId,
                'title' => 'Restored List',
                'position' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('cards')->update(['list_id' => $listId]);
        }

        // 3. Orijinal kisit geri kuruluyor: NOT NULL + cascade FK.
        Schema::table('cards', function (Blueprint $table) {
            $table->unsignedBigInteger('list_id')->nullable(false)->change();
        });

        Schema::table('cards', function (Blueprint $table) {
            $table->foreign('list_id')->references('id')->on('lists')->onDelete('cascade');
        });
    }
};
