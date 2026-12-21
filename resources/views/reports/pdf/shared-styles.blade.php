    h1,
    h2,
    h3,
    p {
        margin: 0;
        padding: 0;
    }

    .report-banner {
        margin: 0 0 16px;
        padding: 0 0 10px;
        border-bottom: 2px solid #116E88;
    }

    .report-kicker {
        margin: 0 0 4px;
        color: #116E88;
        font-size: 9pt;
        font-weight: 600;
    }

    .report-title {
        color: #000E2F;
        font-size: 20pt;
        font-weight: 600;
        line-height: 1.2;
    }

    .report-period {
        margin-top: 4px;
        color: #5D6675;
        font-size: 10pt;
    }

    .report-page--landscape {
        page: landscape;
    }

    .report-page--new {
        page-break-before: always;
        break-before: page;
    }

    .report-shared-section {
        margin-top: 10mm;
    }

    .section-header {
        margin: 0 0 10px;
        padding: 0;
        border-bottom: 0;
        color: #000E2F;
        font-size: 15pt;
        font-weight: 600;
    }

    .section-meta {
        margin: 2px 0 0;
        color: #5D6675;
        font-size: 9.5pt;
    }

    /* Spacing is &nbsp; in the markup: mPDF ignores padding on inline spans. */
    .section-meta__sep {
        color: #AAB1BC;
    }

    .cover-spacer {
        width: 100%;
        border-collapse: collapse;
        margin: 0;
    }

    .cover-spacer td {
        height: 120px;
        padding: 0;
        border: 0;
        font-size: 90pt;
        line-height: 90pt;
    }

    .cover-title {
        margin: 0;
        color: #000E2F;
        font-size: 26pt;
        font-weight: 600;
        line-height: 1.2;
    }

    .cover-subtitle {
        margin: 8px 0 0;
        color: #5D6675;
        font-size: 13pt;
    }

    .cover-accent {
        width: 48px;
        border-collapse: collapse;
        margin: 16px 0 22px;
    }

    .cover-accent td {
        height: 2px;
        padding: 0;
        border: 0;
        background: #116E88;
        font-size: 1px;
        line-height: 1px;
    }

    .cover-meta {
        width: 100%;
        border-collapse: collapse;
        margin: 0;
    }

    .cover-meta th,
    .cover-meta td {
        padding: 10px 0;
        border-bottom: 1px solid #E1E6ED;
        vertical-align: top;
        text-align: left;
    }

    .cover-meta th {
        width: 32%;
        padding-right: 16px;
        color: #5D6675;
        font-size: 9pt;
        font-weight: 600;
    }

    .cover-meta td {
        color: #000E2F;
        font-size: 11pt;
    }

    .cover-people {
        margin: 0;
    }

    .cover-note,
    .placeholder-note {
        margin: 6px 0 0;
        color: #5D6675;
        font-size: 10pt;
    }

    .module-intro {
        margin: 0 0 10px;
        padding: 0 0 5px;
        border-bottom: 1px solid #E1E6ED;
    }

    .module-intro .section-header {
        margin: 0;
        line-height: 1.15;
        padding: 0;
        border-bottom: 0;
    }

    .section-page-count {
        margin-left: 8px;
        color: #5D6675;
        font-size: 10pt;
        font-weight: normal;
    }

    .section-page-count.is-pending {
        visibility: hidden;
    }

    template[data-page-continued] {
        display: none;
    }

    .summary-line {
        width: 100%;
        border-collapse: collapse;
        margin: 0 0 8px;
    }

    .summary-line td {
        padding: 0;
        border: 0;
        vertical-align: baseline;
    }

    .summary-percent {
        color: #000E2F;
        font-size: 20pt;
        font-weight: 600;
        padding-right: 10px;
    }

    .summary-caption {
        color: #5D6675;
        font-size: 10pt;
    }

    .summary-bar {
        width: 100%;
        border-collapse: collapse;
        margin: 0 0 16px;
        table-layout: fixed;
    }

    .summary-bar td {
        height: 6px;
        padding: 0;
        border: 0;
        font-size: 1px;
        line-height: 1px;
    }

    .summary-bar__fill {
        background: #116E88;
    }

    .summary-bar__rest {
        background: #ECEFF3;
    }

    .matrix,
    .report-table {
        width: 100%;
        border-collapse: collapse;
        margin: 0;
        font-variant-numeric: tabular-nums;
    }

    .matrix thead,
    .report-table thead {
        display: table-header-group;
    }

    .matrix tr,
    .report-table tr {
        page-break-inside: avoid;
    }

    .matrix th,
    .matrix td,
    .report-table th,
    .report-table td {
        border: 0;
        background: #ffffff;
        font-weight: normal;
    }

    .matrix th,
    .matrix td {
        padding: 4px {{ \App\Support\Reports\ReportPagePacker::CELL_PADDING_X['matrix'] }}px;
        font-size: 8pt;
        text-align: center;
        vertical-align: middle;
    }

    .matrix th.matrix-label,
    .matrix td.matrix-label,
    .report-table th,
    .report-table td {
        text-align: left;
    }

    .matrix td,
    .report-table td {
        border-bottom: 1px solid #E1E6ED;
    }

    .matrix th,
    .report-table th {
        color: #5D6675;
        border-bottom: 1px solid #CFD5DD;
    }

    .matrix th.matrix-band,
    .matrix tr.matrix-band th,
    .detail-card .detail-banner td,
    .report-table th {
        background: #ECF3F5;
        color: #01495E;
        font-weight: bold;
    }

    .matrix tr.matrix-total td,
    .matrix tr.matrix-group td {
        background: #F0F2F5;
        color: #000E2F;
        font-weight: bold;
        border-bottom: 0;
    }

    .matrix tr.matrix-total td {
        border-top: 1px solid #CFD5DD;
    }

    .matrix tr.matrix-group td {
        text-align: left;
    }

    .matrix tr.matrix-family td {
        background: #F7F8FA;
        color: #000E2F;
        font-weight: bold;
    }

    .matrix td.matrix-indent {
        padding-left: 4mm;
    }

    .contract-table {
        margin-bottom: 14px;
    }

    .matrix tr.contract-open td {
        border-bottom: 0;
    }

    .matrix tr.contract-item td {
        padding-top: 1px;
        color: #5D6675;
        font-size: 7.5pt;
    }

    .matrix tr.contract-item td.matrix-label {
        padding-left: 4mm;
    }

    .report-table th,
    .report-table td {
        padding: 6px {{ \App\Support\Reports\ReportPagePacker::CELL_PADDING_X['report-table'] }}px;
        vertical-align: top;
    }

    .report-table th {
        font-size: 9pt;
    }

    .report-table td {
        font-size: 10pt;
    }

    /* Column widths are set in millimetres on every column. A percentage on only the label makes mPDF break month names mid-word. */
    .matrix-chunk {
        table-layout: fixed;
    }

    .matrix-chunk thead th {
        white-space: nowrap;
    }

    .matrix-gap {
        width: 100%;
        border-collapse: collapse;
        margin: 0;
    }

    .matrix-gap td {
        height: 14pt;
        padding: 0;
        border: 0;
        background: #ffffff;
        font-size: 1px;
        line-height: 1px;
    }

    .provider-matrix th,
    .provider-matrix td {
        padding: 4px {{ \App\Support\Reports\ReportPagePacker::CELL_PADDING_X['provider-matrix'] }}px;
    }

    .matrix .column-sublabel {
        font-size: 7pt;
    }

    .matrix.cert-matrix {
        margin-bottom: 8px;
    }

    .matrix.cert-matrix th,
    .matrix.cert-matrix td {
        font-size: 7pt;
        padding: 3px {{ \App\Support\Reports\ReportPagePacker::CELL_PADDING_X['cert-matrix'] }}px;
    }

    .matrix .cert-unenrolled {
        color: #5D6675;
    }

    .matrix-note {
        margin: 4px 0;
        color: #5D6675;
        font-size: 8pt;
    }

    .group-heading {
        margin: 14px 0 6px;
        color: #000E2F;
        font-size: 12pt;
        font-weight: 600;
    }

    .bullet-list {
        margin: 0 0 10px;
        padding: 0 0 0 18px;
    }

    .bullet-list li {
        margin: 0 0 3px;
    }

    .detail-card {
        width: 100%;
        margin: 0 0 12px;
        border-collapse: collapse;
        page-break-inside: avoid;
    }

    .detail-card th,
    .detail-card td {
        padding: 6px {{ \App\Support\Reports\ReportPagePacker::CELL_PADDING_X['detail-card'] }}px;
        border: 0;
        border-bottom: 1px solid #E1E6ED;
        text-align: left;
        vertical-align: top;
        font-size: 10pt;
    }

    .detail-card th {
        width: 22%;
        background: #ffffff;
        color: #5D6675;
        font-size: 8pt;
        font-weight: 600;
    }

    .detail-card .detail-banner td {
        border-bottom: 0;
    }

    .detail-card .detail-date {
        font-size: 9pt;
    }

    .detail-card .detail-title {
        font-size: 11pt;
    }
