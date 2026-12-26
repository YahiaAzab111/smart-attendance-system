<?php

namespace App\Support;

class ArabicHelper
{
    /**
     * Weekdays map with Egyptian Arabic labels (Week starts on Saturday).
     */
    public const WEEKDAYS = [
        'sat' => 'السبت',
        'sun' => 'الأحد',
        'mon' => 'الإثنين',
        'tue' => 'الثلاثاء',
        'wed' => 'الأربعاء',
        'thu' => 'الخميس',
        'fri' => 'الجمعة',
    ];

    /**
     * Normalize Arabic-Indic and Eastern-Arabic digits to standard Western digits.
     */
    public static function normalizeDigits(string $str): string
    {
        $arabicIndic = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
        $persian = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        $standard = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

        $str = str_replace($arabicIndic, $standard, $str);
        return str_replace($persian, $standard, $str);
    }

    /**
     * Normalize Arabic text: strip diacritics (tashkeel), unify alef, yaa, taa marbuta.
     */
    public static function normalizeArabic(?string $str): string
    {
        if ($str === null || $str === '') {
            return '';
        }

        $str = self::normalizeDigits(trim($str));

        // Strip diacritics (Tashkeel)
        $tashkeel = [
            '~[\x{064B}-\x{0652}]~u', // Fathatan, Dammatan, Kasratan, Fatha, Damma, Kasra, Shadda, Sukun
            '~[\x{0670}]~u',           // Dagger alif
            '~[\x{0640}]~u',           // Tatweel
        ];
        $str = preg_replace($tashkeel, '', $str);

        // Normalize Alefs
        $str = preg_replace('~[إأآٱ]~u', 'ا', $str);

        // Normalize Yaa / Alef Maksura
        $str = preg_replace('~ى~u', 'ي', $str);

        // Normalize Taa Marbuta
        $str = preg_replace('~ة~u', 'ه', $str);

        // Collapse multiple spaces
        $str = preg_replace('~\s+~u', ' ', $str);

        return trim($str);
    }

    /**
     * Get the Arabic label for a weekday code.
     */
    public static function weekdayLabel(string $code): string
    {
        return self::WEEKDAYS[strtolower($code)] ?? $code;
    }

    /**
     * Normalize a university ID for QR code content / lookup:
     *   - Trim whitespace and remove any internal spaces
     *   - Uppercase letters
     *   - Convert Arabic-Indic digits (٠١٢٣...) and Persian digits (۰۱۲۳...) to Western digits
     */
    public static function normalizeUniversityId(string $id): string
    {
        $id = trim($id);
        // remove any whitespace/spaces
        $id = preg_replace('/\s+/u', '', $id);
        $id = strtr($id, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
        return strtoupper($id);
    }

    /**
     * Normalize a search query: strip diacritics, unify Alef forms, lowercase.
     */
    public static function normalizeSearch(string $q): string
    {
        return mb_strtolower(self::normalizeArabic($q));
    }
}
