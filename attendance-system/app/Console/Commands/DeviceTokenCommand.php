<?php

namespace App\Console\Commands;

use App\Http\Middleware\EnsureDeviceToken;
use Illuminate\Console\Command;

class DeviceTokenCommand extends Command
{
    protected $signature   = 'app:device-token';
    protected $description = 'اعرض أو اعمل device token للجهاز ده';

    public function handle(): int
    {
        $token = EnsureDeviceToken::resolveToken();
        $this->line('Device Token:');
        $this->info($token);
        return 0;
    }
}
