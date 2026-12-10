<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The language a source is written in (step 14.604, backlog item 138): its texts and the descriptions taken from it
 * carry it as their `lang` on a page of another language. A source is Persian unless it is listed here; the lists
 * were drawn from the titles, and the panel's source form corrects one. The table has a few hundred rows.
 */
return new class extends Migration
{
    private const ARABIC = [
            'dharia', 'kashf', 'idah', 'hadiyya', 'sarkis', 'kalam-turath', 'kashf-hujub', 'zaydiyya', 'sezgin',
            'dhakhair', 'musawwara', 'kashshaf', 'hilli', 'mujam-tarikh', 'shamil-hadith', 'ahl-al-bayt',
            'yemen-masadir', 'fihris-faharis', 'kahhala', 'zirikli', 'ayan', 'rawdat', 'fuqaha', 'mosaffa',
            'tabaqat', 'zaydi-alam', 'riyad', 'siyar', 'mawsuat-imamiyya', 'muallifi-shia', 'amal', 'tarajim-rijal',
            'uyun', 'wafi', 'shadharat', 'wafayat', 'tarikh-baghdad', 'daw-lami', 'bughya', 'durar-kamina',
            'tahdhib-tahdhib', 'kuna-alqab', 'mujam-udaba', 'tabaqat-shafiiyya', 'mujam-rijal-hadith',
            'tanqih-maqal', 'jami-ruwat', 'qamus-rijal', 'lisan-mizan', 'tadhkirat-huffaz', 'nuzhat-khawatir',
            'tahdhib-kamal', 'khulasat-athar', 'silk-durar', 'mizan-itidal', 'inbah-ruwat', 'dhayl-hanabila',
            'tarikh-kabir', 'majma-rijal', 'rijal-najashi', 'jarh-tadil', 'bahjat-amal', 'taqrib-tahdhib',
            'tabaqat-ibn-saad', 'tabaqat-shafiiyya-shuhba', 'rijal-fikr', 'badr-tali', 'talkhis-majma-adab',
            'tadwin-rafii', 'fawat-wafayat', 'kawakib-saira', 'ansab-samani', 'usd-ghaba', 'hilyat-awliya',
            'kamil-ibn-adi', 'tabaqat-qurra', 'tabaqat-shafiiyya-asnawi', 'duafa-uqayli', 'catalogue-e03152c7df86',
            'catalogue-2a6bc0a5cedd', 'catalogue-113ca06aafe0', 'catalogue-92b3d5e41c52', 'catalogue-cddd31891851',
            'amir-najaf', 'mosul-awqaf', 'baghdad-awqaf', 'majma-iraq', 'nujum-zahira', 'mirat-jinan', 'ibar',
            'bidaya', 'muntazam', 'majma-zawaid', 'manaqib-shahrashub', 'sharh-nahj-hadid', 'mustadrak-hakim',
            'kanz-ummal', 'kamil-athir', 'wasail', 'mujam-kabir-tabarani', 'jam-jawami', 'musnad-ahmad', 'fath-bari',
            'faraid-simtayn', 'shawahid-tanzil', 'minhaj-sunna', 'ilal-mutanahiya', 'ajaib-athar', 'wafa-wafa',
            'marifa-tarikh', 'mushkil-athar', 'mudih-awham',
    ];

    private const OTHER = ['brockelmann' => 'de', 'brockelmann-suppl' => 'de', 'storey' => 'en', 'rieu' => 'en', 'fihrist' => 'en', 'vhmml' => 'en'];

    public function up(): void
    {
        Schema::table('sources', function (Blueprint $table) {
            $table->string('language', 10)->default('fa');
        });

        DB::table('sources')->whereIn('code', self::ARABIC)->update(['language' => 'ar']);
        foreach (self::OTHER as $code => $language) {
            DB::table('sources')->where('code', $code)->update(['language' => $language]);
        }
    }

    public function down(): void
    {
        Schema::table('sources', function (Blueprint $table) {
            $table->dropColumn('language');
        });
    }
};
