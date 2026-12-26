<?php

namespace App\Console\Commands;

use App\Services\SessionGeneratorService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class GenerateSessionsCommand extends Command
{
    protected $signature = 'sessions:generate {date? : التاريخ بصيغة YYYY-MM-DD (افتراضياً تاريخ اليوم)}';
    protected $description = 'توليد جلسات الحضور لجميع الجداول الأكاديمية المطابقة لتاريخ محدد';

    public function handle(SessionGeneratorService $service): int
    {
        $date = $this->argument('date') ?: Carbon::today()->toDateString();

        $this->info("جاري توليد الجلسات لتاريخ: {$date} ...");
        $sessions = $service->generateForDate($date);

        $this->info("تم توليد {$sessions->count()} جلسة بنجاح.");
        return self::SUCCESS;
    }
}
