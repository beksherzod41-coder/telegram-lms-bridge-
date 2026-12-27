<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->bigInteger('telegram_chat_id')->nullable()->unique()->after('locale');
            $table->string('telegram_username', 64)->nullable()->after('telegram_chat_id');
            $table->string('telegram_locale', 5)->nullable()->after('telegram_username');
            $table->boolean('telegram_notify')->default(true)->after('telegram_locale');
            $table->timestamp('telegram_linked_at')->nullable()->after('telegram_notify');
        });

        // Bir martalik xabarlar qayta yuborilmasligi uchun (masalan, “muddatga 24 soat qoldi”)
        Schema::create('telegram_sent', function (Blueprint $table) {
            $table->string('key', 120)->primary();
            $table->timestamp('sent_at')->useCurrent();
        });

        // Bot ishga tushganda allaqachon ochiq boʻlgan vazifalar uchun “yangi vazifa ochildi” yuborilmaydi
        $now = now();
        $keys = DB::table('tasks')->where('status', 'published')
            ->where(fn ($q) => $q->whereNull('opens_at')->orWhere('opens_at', '<=', $now))
            ->pluck('id')->map(fn ($id) => ['key' => "task_open:{$id}", 'sent_at' => $now])->all();
        $keys = array_merge($keys, DB::table('tasks')->whereNotNull('due_at')->where('due_at', '<=', $now)
            ->pluck('id')->map(fn ($id) => ['key' => "task_closed:{$id}", 'sent_at' => $now])->all());
        foreach (array_chunk($keys, 500) as $chunk) {
            DB::table('telegram_sent')->insertOrIgnore($chunk);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_sent');
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['telegram_chat_id']);
            $table->dropColumn(['telegram_chat_id', 'telegram_username', 'telegram_locale', 'telegram_notify', 'telegram_linked_at']);
        });
    }
};
