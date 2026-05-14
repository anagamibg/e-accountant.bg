<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Closing account prefixes
    |--------------------------------------------------------------------------
    |
    | Postings whose contra account starts with one of these prefixes are
    | year-end or period-end closing entries. They are excluded from revenue
    | and expense aggregates, otherwise closing revenue into retained earnings
    | would cancel out the profit and loss for the period.
    |
    | Overridable per company via companies.closing_account_prefixes.
    |
    */

    'closing_account_prefixes' => ['12'],

    /*
    |--------------------------------------------------------------------------
    | Account groups used by the dashboards
    |--------------------------------------------------------------------------
    |
    | Prefixes of the Bulgarian national chart of accounts. "natural_side"
    | states whether the balance of the group normally sits on the debit (D)
    | or credit (C) side, which decides the sign shown in the UI.
    |
    */

    'groups' => [
        'revenue' => ['prefixes' => ['70'], 'natural_side' => 'C'],
        'other_revenue' => ['prefixes' => ['71', '72', '79'], 'natural_side' => 'C'],
        'financial_revenue' => ['prefixes' => ['72'], 'natural_side' => 'C'],
        'expenses' => ['prefixes' => ['60'], 'natural_side' => 'D'],
        'financial_expenses' => ['prefixes' => ['62'], 'natural_side' => 'D'],
        'other_expenses' => ['prefixes' => ['61', '69'], 'natural_side' => 'D'],
        'cash' => ['prefixes' => ['50'], 'natural_side' => 'D'],
        'receivables' => ['prefixes' => ['41'], 'natural_side' => 'D'],
        'payables' => ['prefixes' => ['40'], 'natural_side' => 'C'],
        'payroll' => ['prefixes' => ['604', '605', '42', '46'], 'natural_side' => 'D'],
        'vat' => ['prefixes' => ['453'], 'natural_side' => 'D'],
        'taxes' => ['prefixes' => ['452', '454', '455', '459'], 'natural_side' => 'C'],
        'equity' => ['prefixes' => ['10', '11', '12'], 'natural_side' => 'C'],
        'fixed_assets' => ['prefixes' => ['20', '21', '22', '23', '24'], 'natural_side' => 'D'],
        'inventory' => ['prefixes' => ['30', '31', '32', '33'], 'natural_side' => 'D'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Economic elements
    |--------------------------------------------------------------------------
    |
    | Short names for the synthetic accounts the breakdown charts split by.
    | The national chart's own wording — "Разходи за социални осигуровки и
    | надбавки" — is written to be unambiguous in a ledger, not to fit beside
    | a bar, and a chart that truncates its labels answers nothing.
    |
    | Bulgarian in both languages, like every other account name in the
    | portal: the names come off the customer's own reports, and translating
    | half of them would make the two impossible to reconcile.
    |
    */

    'elements' => [
        '601' => 'Материали',
        '602' => 'Външни услуги',
        '603' => 'Амортизации',
        '604' => 'Заплати',
        '605' => 'Осигуровки',
        '606' => 'Данъци и такси',
        '607' => 'Провизии',
        '608' => 'Бъдещи периоди',
        '609' => 'Други разходи',
        '621' => 'Лихви',
        '622' => 'Инвестиции',
        '623' => 'Финансови активи',
        '624' => 'Валутни операции',
        '625' => 'Преоценки',
        '629' => 'Други финансови',
        '701' => 'Продукция',
        '702' => 'Стоки',
        '703' => 'Услуги',
        '704' => 'Дълготрайни активи',
        '705' => 'Материали',
        '706' => 'Инвестиции',
        '709' => 'Други продажби',
    ],

    /*
    |--------------------------------------------------------------------------
    | VAT accounts
    |--------------------------------------------------------------------------
    */

    'vat_accounts' => [
        'input' => '4531',      // Начислен ДДС за покупките
        'output' => '4532',     // Начислен ДДС за продажбите
        'refundable' => '4538', // ДДС за възстановяване
        'payable' => '4539',    // ДДС за внасяне
    ],

    /*
    |--------------------------------------------------------------------------
    | Currency
    |--------------------------------------------------------------------------
    |
    | Bulgaria adopted the euro on 1 January 2026. Reports for earlier periods
    | are denominated in BGN; the fixed rate below is used only for display
    | when a chart spans the changeover.
    |
    */

    'display_currency' => 'EUR',
    'bgn_to_eur_rate' => 1.95583,

    // Printed reports often state no currency at all. The changeover date is
    // then the only thing that can decide it, so it lives here rather than in
    // a parser, where a second parser would eventually disagree with it.
    'euro_from' => '2026-01-01',

    /*
    |--------------------------------------------------------------------------
    | Upload limits
    |--------------------------------------------------------------------------
    */

    'upload' => [
        'max_files' => 3,
        'max_size_kb' => 20480,
        'extensions' => ['xls', 'xlsx', 'csv', 'pdf'],
        // Files larger than this are parsed on the queue instead of inline.
        'sync_parse_max_bytes' => 2 * 1024 * 1024,
        'head_rows' => 30,
        'chunk_rows' => 2000,
        'insert_batch' => 1000,
        // Upper bounds protecting the readers against sparse-coordinate,
        // ZIP-decompression, HTML span, and PDF object/stream/CMap/page-tree amplification.
        'max_rows' => 100_000,
        'max_columns' => 64,
        'max_uncompressed_bytes' => 64 * 1024 * 1024,
        // Tighter uncompressed XML ceiling for synchronous web-worker sniffing/parsing;
        // ZIP workbooks between this and max_uncompressed_bytes defer to the 1 GB CLI worker.
        'sync_max_uncompressed_bytes' => 6 * 1024 * 1024,
        'max_zip_entries' => 500,
        'html_max_bytes' => 16 * 1024 * 1024,
        'html_max_span' => 1_000,
        'pdf_max_decoded_bytes' => 32 * 1024 * 1024,
        'pdf_max_objects' => 20_000,
        'pdf_max_pages' => 1_000,
        'pdf_max_lzw_steps' => 2_000_000,
        'pdf_max_cmap_entries' => 4_096,
        'pdf_max_page_contents_entries' => 256,
        'pdf_max_page_content_bytes' => 4 * 1024 * 1024,
    ],

    /*
    |--------------------------------------------------------------------------
    | Years an upload form offers
    |--------------------------------------------------------------------------
    |
    | The list runs from the year below up to the year the clock is in, so it
    | gains 2027 on 1 January 2027 without anybody editing this file. Nothing
    | is offered ahead of today: both forms file work that has already
    | happened.
    |
    | App\Support\Period::selectableYears() is the one place that reads this.
    |
    */

    'periods' => [
        // The first year the portal keeps books for. Everything up to the
        // current year is offered, so the list grows by itself; this is the
        // only end of it anybody ever has to decide.
        'first_year' => 2025,
        // Earliest calendar year accepted by period pickers and upload rules.
        'min_year' => 2000,
        // Maximum span (in calendar months) a custom period query may cover,
        // preventing a single request from fanning out into thousands of
        // monthly snapshot queries.
        'max_custom_months' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Customer document folder
    |--------------------------------------------------------------------------
    |
    | Limits for the files a customer uploads for their accountant. These are
    | not accounting reports and nothing is read out of them, so the list is
    | about what an office actually sends: a scan, a photo of a till receipt,
    | a contract from a word processor.
    |
    | max_total_kb is enforced both in the browser (to avoid an unexplained PHP
    | post_max_size rejection) and on the server in UploadDocumentRequest.
    | archive_max_files and archive_max_bytes bound synchronous ZIP generation
    | so a single web worker cannot be starved or exhaust disk space.
    |
    */

    'documents' => [
        'max_files' => 15,
        'max_size_kb' => 20480,
        'max_total_kb' => 51200,
        'archive_max_files' => 200,
        'archive_max_bytes' => 100 * 1024 * 1024,
        'extensions' => [
            'pdf', 'jpg', 'jpeg', 'png', 'webp', 'heic', 'heif',
            'doc', 'docx', 'odt', 'xls', 'xlsx', 'ods', 'csv', 'txt',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Stale company threshold (days without a new import)
    |--------------------------------------------------------------------------
    */

    'stale_after_days' => 45,
];
