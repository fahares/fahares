# دادۀ باز فهارس · Fahares open data

**انتشار {release}** · ساخته‌شده در {date} · <https://fahares.net>

<div dir="rtl">

[فهارس](https://fahares.net) پایگاه نسخه‌های خطی جهان اسلام است: نسخه‌ها، آثار، اشخاص، کتابخانه‌ها و منابع، و پیوند آن‌ها با هم. این مجموعه همۀ دادۀ قابل انتشار فهارس است، در چند قالب.

## دریافت

پرونده‌های هر انتشار در [Releases](https://github.com/fahares/fahares-data/releases) است: یک zip برای هر قالب (CSV، JSON Lines، XLSX، Parquet) و پایگاه SQLite. پوشۀ `sample/` در خود مخزن، بیست ردیف نخست هر جدول را برای آشنایی دارد. مجموعه با فرمان [`data:open-export`](https://github.com/fahares/fahares/blob/main/app/Console/Commands/OpenDataExportCommand.php) ساخته می‌شود و فهرست ستون‌های منتشرشده در [`app/OpenData/Tables.php`](https://github.com/fahares/fahares/blob/main/app/OpenData/Tables.php) است.

## چه چیزی در این مجموعه هست

| جدول | عنوان | Title | ردیف |
|---|---|---|---|
{tables}

شرح هر ستون، با نوع و عنوانش، در `datapackage.json` است ([Frictionless Data](https://specs.frictionlessdata.io/data-package/)). شمار ردیف‌ها، اندازه و sha256 هر پرونده در `manifest.json` است.

## چه چیزی نیست

- دادۀ کاربران سایت: حساب‌ها، یادداشت‌ها، پیشنهادها و آمار.
- ارجاع‌ها، پیوندها و گزاره‌هایی که رد شده‌اند یا هنوز پیشنهادند.
- متن منابع: متن صفحه‌ها و متن مدخل‌ها. این‌ها در انتشارهای بعدی، منبع‌به‌منبع، می‌آیند.
- ترجمه‌های ماشینی.

## چند نکته برای خواندن داده

- **شناسه‌ها پایدارند.** هر رکورد نشانی صفحه‌اش را در فهارس دارد (`url`). رکوردی که در رکورد دیگری ادغام شده، در جدول `redirects` به شناسۀ ماندگار می‌رسد.
- **دادۀ خودکار نشانه دارد.** نام عربی اشخاص از سه مأخذ است (`name_ar_source`: دستی، قاعده، مدل زبانی). یادداشت‌های نسخه‌ها خواننده‌شان را دارند (`reader`: انسان، مدل زبانی، فهرست برخط). ارجاع‌ها وضع بازبینی و روش تطبیق دارند (`status`, `origin`, `match_method`). جدول `date_estimates` تخمین است، نه تاریخ گفته‌شده در منبع.
- **مأخذ دست دوم.** فنخا و چند فهرست مشترک دیگر از منابع دیگر گرد آمده‌اند (`secondhand`). کنار هر ارجاع، `record_has_firsthand` می‌گوید آن رکورد مأخذ دست‌اولی با برگه یا متن دارد یا نه.
- **تاریخ‌ها قمری‌اند**، مگر نام ستون چیز دیگری بگوید (`_solar`، `_gregorian`).

## قالب‌ها

- `csv/` برای هر جدول یک CSV (UTF-8 با BOM، تا اکسل فارسی را درست باز کند).
- `jsonl/` برای هر جدول یک JSON Lines.
- `xlsx/` برای هر جدول یک کاربرگ اکسل.
- `parquet/` برای هر جدول یک Parquet (فشرده با zstd، با نوع هر ستون)، برای pandas، R، DuckDB و Spark.
- `fahares.sqlite` همۀ جدول‌ها در یک پایگاه SQLite، با کلیدها و نمایه‌ها.

## شرط استفاده و شیوۀ استناد

این داده با مجوز [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/deed.fa) منتشر می‌شود. در هر استفاده، سه چیز را بیاورید: نام فهارس، نسخۀ انتشار (یا DOI آن)، و پیوند به فهارس (<https://fahares.net>، و اگر می‌شود نشانی خود رکورد). DOI همۀ انتشارها در Zenodo: [10.5281/zenodo.25334433](https://doi.org/10.5281/zenodo.25334433)؛ هر انتشار DOI خودش را هم دارد.

> فهارس: پایگاه نسخه‌های خطی جهان اسلام، دادۀ باز، انتشار {release}. https://fahares.net

</div>

<div dir="rtl" lang="ar">

> فهارس: قاعدة بيانات المخطوطات في العالم الإسلامي، البيانات المفتوحة، إصدار {release}. https://fahares.net

</div>

## English

[Fahares](https://fahares.net) is a database of the manuscripts of the Islamic world: manuscripts, works, people, libraries and sources, and the links between them. This is all of its publishable data, in several formats: CSV (UTF-8 with BOM), JSON Lines, XLSX, Parquet (typed, zstd) and SQLite. `datapackage.json` describes every column; `manifest.json` gives the rows, sizes and checksums.

Not included: the site's user data; rejected or proposed links and claims; the texts of the sources (page and entry texts, to come in later releases); machine translations. Machine-made values are marked (`name_ar_source`, `reader`, `status`, `origin`, `match_method`), `date_estimates` holds inferred ranges, and `secondhand` marks compiled sources such as Fankha. Years are Hijri unless a column says otherwise.

Download each release's files from [Releases](https://github.com/fahares/fahares-data/releases); `sample/` holds the first twenty rows of every table. The set is built by the [`data:open-export`](https://github.com/fahares/fahares/blob/main/app/Console/Commands/OpenDataExportCommand.php) command.

Licensed under [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). Please cite Fahares with the release (or its DOI) and a link to <https://fahares.net>. Zenodo DOI (all releases): [10.5281/zenodo.25334433](https://doi.org/10.5281/zenodo.25334433); each release also has its own DOI.

> Fahares: Database of the Manuscripts of the Islamic World, open data, release {release}. https://fahares.net

```bibtex
@misc{fahares_open_data,
  title  = {Fahares: Database of the Manuscripts of the Islamic World, open data},
  author = {{Fahares}},
  year   = {{release}},
  note   = {Release {release}},
  doi    = {10.5281/zenodo.25334433},
  url    = {https://fahares.net}
}
```
