<?php

return [

    /*
    |--------------------------------------------------------------------------
    | PDF driver
    |--------------------------------------------------------------------------
    |
    | Supported: "mpdf", "gotenberg", "cloudflare".
    | mPDF is the default so tests, CI, and a zero-infra deploy can render
    | agreement reports without Gotenberg or Cloudflare.
    |
    */

    'pdf_driver' => env('REPORT_PDF_DRIVER', 'mpdf'),

    /*
    |--------------------------------------------------------------------------
    | Private storage directory
    |--------------------------------------------------------------------------
    |
    | Exported PDFs are written here on the default filesystem disk.
    |
    */

    'storage_directory' => 'agreement-reports',

];
