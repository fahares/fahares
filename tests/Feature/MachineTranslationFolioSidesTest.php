<?php

namespace Tests\Feature;

use App\Console\Commands\MachineTranslationFolioSidesCommand;
use App\Models\MachineTextTranslation;
use App\Support\MachineTranslations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Step 14.862: the folio sides of stored Arabic translations become «أ/ب», read from the Persian text */
class MachineTranslationFolioSidesTest extends TestCase
{
    private function note(string $fa, string $ar, string $origin = 'machine'): MachineTextTranslation
    {
        $manuscript = \App\Models\Manuscript::create(['work_id' => \App\Models\Work::create(['primary_title' => 'اثر برگ', 'clean_title' => 'اثر برگ',
            'slug' => 'fs-' . uniqid(), 'volume_number' => 1, 'page_start' => 1])->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1, 'raw_text' => 'x']);
        DB::table('manuscript_notes')->insert(['manuscript_id' => $manuscript->id, 'type' => 'annex', 'text' => $fa, 'position' => 0, 'typed_by' => 'rule', 'created_at' => now(), 'updated_at' => now()]);

        return MachineTextTranslation::create(['source_hash' => MachineTranslations::hash($fa), 'locale' => 'ar', 'value' => $ar, 'origin' => $origin, 'model' => 'm']);
    }

    public function test_the_sides_are_read_from_the_persian_text()
    {
        $this->assertSame(['53ر' => true, '111پ' => true], MachineTranslationFolioSidesCommand::sides('برگ ۵۳ر-111پ و فصل 2 و 3'));

        $plain = $this->note('در برگ 6پ-7ر شعری است', 'في الورقة 6ظ-7و شعر');
        $kept = $this->note('در 9ر-15پ بندی است', 'في 9ر-15پ فقرة');
        $wrong = $this->note('در برگهای 2ر تا 6ر فهرست', 'في الأوراق 2ظ إلى 6ظ الفهرس');
        $and = $this->note('فصل 2 و 3 را دارد، برگ 4ر', 'فيه الفصلان 2 و 3، الورقة 4و');
        $latin = $this->note('Witnessed by x, fol. 6v, 18r', 'شهد عليها فلان، الورقة 6ظ، 18و');
        $half = $this->note("برگ ۴۳۹\u{200C}پ: تمت", 'الورقة ۴۳۹ظ: تمت');
        $date = $this->note('از سال 88 تا 98 (1088-1098ظ) ثبت شده', 'من سنة 88 إلى 98 (1088-1098ظ)');
        $apart = $this->note('ص 146ب 147 از سفینه', 'ص 146 و 147 من السفينة');
        $person = $this->note('در برگ 8پ', 'في الورقة 8ظ', 'edited');

        $this->artisan('mt:folio-sides')->assertSuccessful();
        $this->assertSame('في الورقة 6ظ-7و شعر', $plain->fresh()->value);

        $this->artisan('mt:folio-sides', ['--write' => true])->assertSuccessful();
        $this->assertSame('في الورقة 6ب-7أ شعر', $plain->fresh()->value);
        $this->assertSame('في 9أ-15ب فقرة', $kept->fresh()->value);
        // the model wrote the recto as a verso: the Persian text decides
        $this->assertSame('في الأوراق 2أ إلى 6أ الفهرس', $wrong->fresh()->value);
        // «2 و 3» is «and», not a recto
        $this->assertSame('فيه الفصلان 2 و 3، الورقة 4أ', $and->fresh()->value);
        $this->assertSame('في الورقة 8ظ', $person->fresh()->value);
        // a «و» standing apart is «and» unless the text has that folio as a recto
        $this->assertSame('ص 146 و 147 من السفينة', $apart->fresh()->value);
        $this->assertSame('شهد عليها فلان، الورقة 6ب، 18أ', $latin->fresh()->value);
        $this->assertSame('الورقة ۴۳۹ب: تمت', $half->fresh()->value);
        // «ظ» for «ظاهراً» after a date is not a side
        $this->assertSame('من سنة 88 إلى 98 (1088-1098ظ)', $date->fresh()->value);

        // a second run changes nothing
        $before = MachineTextTranslation::pluck('value', 'id')->all();
        $this->artisan('mt:folio-sides', ['--write' => true])->assertSuccessful();
        $this->assertSame($before, MachineTextTranslation::pluck('value', 'id')->all());
    }
}
