<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Device;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class SetupCommand extends Command
{
    protected $signature = 'app:setup';
    protected $description = 'إعداد النظام الأولي وإنشاء حساب المنسق الأول (يعمل فقط وقاعدة البيانات فارغة)';

    public function handle(): int
    {
        if (User::count() > 0) {
            $this->error('تم إعداد النظام بالفعل قبل كده ومينفعش يتعاد.');
            return self::FAILURE;
        }

        $this->info('=== الإعداد الأولي لنظام الحضور الجامعي ===');

        $name = $this->ask('اسم المنسق (مثال: د. أحمد علي)');
        $email = $this->ask('الإيميل الجامعي');
        $password = $this->secret('كلمة المرور (على الأقل 6 حروف)');

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
        ], [
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'password' => 'required|string|min:6',
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }
            return self::FAILURE;
        }

        Device::ensureRegistered();

        $user = User::create([
            'id' => Str::uuid()->toString(),
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'role' => 'doctor',
            'is_coordinator' => 1,
            'is_active' => 1,
        ]);

        $this->info("تم إنشاء حساب المنسق الأول بنجاح ({$user->name} - {$user->email}).");
        return self::SUCCESS;
    }
}
