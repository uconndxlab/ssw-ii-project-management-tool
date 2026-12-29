<style>
.report-paper-scope {
    * {
        box-sizing: border-box;
    }

    /* mPDF reads cell widths without padding; ReportPagePacker::cellWidth() prints them that way. */
    td,
    th {
        box-sizing: content-box;
    }

    & {
        color: #000E2F;
        background: #ffffff;
        font-family: 'DejaVu Sans Condensed', sans-serif;
        font-size: 11pt;
        line-height: 1.4;
    }

    /* mPDF sets table cells at about 1.2, and page chunks are sized to the PDF. */
    td,
    th {
        line-height: 1.2;
    }

    @include('reports.pdf.shared-styles')
}
</style>
