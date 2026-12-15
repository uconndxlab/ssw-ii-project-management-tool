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

    .report-page--break {
        page-break-after: always;
    }

    .section-header {
        margin: 0 0 10px;
        padding: 0;
        border-bottom: 0;
        color: #000E2F;
        font-size: 15pt;
        font-weight: 600;
    }

    .section-eyebrow {
        margin: 0 0 2px;
        color: #5D6675;
        font-size: 9pt;
    }

    .section-subtitle {
        margin-top: 2px;
        color: #5D6675;
        font-size: 10pt;
        font-weight: 400;
    }

    .report-table {
        width: 100%;
        border-collapse: collapse;
        font-variant-numeric: tabular-nums;
    }

    .report-table thead {
        display: table-header-group;
    }

    .report-table th,
    .report-table td {
        padding: 6px 8px;
        border-bottom: 1px solid #E1E6ED;
        text-align: left;
        vertical-align: top;
    }

    .report-table th {
        background: #F0F2F5;
        color: #000E2F;
        font-size: 9pt;
        font-weight: 600;
    }

    .report-table td {
        font-size: 10pt;
    }

    .report-table tr {
        page-break-inside: avoid;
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
        margin: 0 0 14px;
        padding: 0 0 8px;
        border-bottom: 1px solid #E1E6ED;
    }

    .module-intro .section-header {
        margin: 6px 0 0;
        padding: 0;
        border-bottom: 0;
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

    .matrix {
        width: 100%;
        border-collapse: collapse;
        margin: 0;
        font-variant-numeric: tabular-nums;
    }

    .matrix th,
    .matrix td {
        border: 0;
        padding: 4px 6px;
        font-size: 8pt;
        text-align: right;
        vertical-align: middle;
        background: #ffffff;
    }

    .matrix td {
        border-bottom: 1px solid #E1E6ED;
    }

    .matrix thead th {
        background: #ffffff;
        color: #5D6675;
        font-size: 8pt;
        font-weight: 600;
        text-align: center;
        border-bottom: 1px solid #CFD5DD;
    }

    .matrix thead th.matrix-year {
        background: #F0F2F5;
        color: #000E2F;
        font-weight: 600;
        border-bottom: 0;
    }

    .matrix thead th.matrix-candidate {
        background: #ECF3F5;
        color: #01495E;
        text-align: center;
    }

    .matrix th.matrix-label,
    .matrix td.matrix-label {
        text-align: left;
        font-weight: 600;
        color: #000E2F;
    }

    .matrix-chunk {
        table-layout: fixed;
    }

    .matrix-chunk .matrix-label {
        width: 34%;
    }

    .matrix-gap {
        width: 100%;
        border-collapse: collapse;
        margin: 0;
    }

    .matrix-gap td {
        height: 6pt;
        padding: 0;
        border: 0;
        background: #ffffff;
        font-size: 1px;
        line-height: 1px;
    }

    .matrix .matrix-year-line {
        width: 100%;
        margin: 0;
        border-collapse: collapse;
    }

    .matrix .matrix-year-line td {
        padding: 0;
        border: 0;
        background: transparent;
        color: #000E2F;
        font-size: 8pt;
        font-weight: 600;
        text-align: left;
        vertical-align: middle;
    }

    .matrix .matrix-year-line .matrix-continued {
        width: 1%;
        color: #5D6675;
        font-size: 7pt;
        font-weight: 400;
        text-align: right;
        white-space: nowrap;
    }

    /* No fixed widths here: mPDF then sizes each column to its longest word and never splits a header mid-word. */
    .provider-matrix th,
    .provider-matrix td {
        padding: 4px 3px;
    }

    .provider-matrix th {
        white-space: normal;
        font-size: 7pt;
    }

    .provider-matrix .matrix-text {
        white-space: nowrap;
    }

    .matrix tr.matrix-total td {
        background: transparent;
        font-weight: 600;
        border-top: 1px solid #000E2F;
        border-bottom: 0;
        color: #000E2F;
    }

    .matrix tr {
        page-break-inside: avoid;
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

    .matrix thead {
        display: table-header-group;
    }

    .matrix tr.matrix-group td {
        background: #F0F2F5;
        color: #000E2F;
        font-weight: 600;
        text-align: left;
        border-bottom: 0;
    }

    .matrix .matrix-subhead {
        font-size: 7pt;
        text-align: center;
    }

    .matrix.cert-matrix th,
    .matrix.cert-matrix td {
        font-size: 7pt;
        padding: 3px 4px;
        white-space: normal;
    }

    .matrix .cert-unenrolled {
        color: #5D6675;
        text-align: center;
    }

    .matrix .matrix-text {
        font-weight: 400;
        text-align: left;
    }

    .matrix .column-sublabel {
        color: #5D6675;
        font-size: 7pt;
        font-weight: 400;
    }

    .cert-band-break,
    [data-page-break] {
        page-break-before: always;
    }

    .detail-card {
        width: 100%;
        margin: 0 0 12px;
        border-collapse: collapse;
        page-break-inside: avoid;
    }

    .detail-card th,
    .detail-card td {
        padding: 6px 8px;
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
        background: #F0F2F5;
        color: #000E2F;
        font-weight: 600;
        border-bottom: 0;
    }

    .detail-card .detail-date {
        color: #000E2F;
        font-size: 9pt;
        font-weight: 600;
    }

    .detail-card .detail-title {
        color: #000E2F;
        font-size: 11pt;
    }
