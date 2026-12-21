<style>
    @page {
        size: Letter portrait;
        margin: 14mm 14mm 18mm 14mm;

        @bottom-left {
            content: "Agreement report";
            font-family: 'DejaVu Sans Condensed', sans-serif;
            font-size: 8pt;
            color: #4E4C59;
        }

        @bottom-right {
            content: "Page " counter(page) " of " counter(pages);
            font-family: 'DejaVu Sans Condensed', sans-serif;
            font-size: 8pt;
            color: #4E4C59;
        }
    }

    @page landscape {
        size: Letter landscape;
        margin: 14mm 14mm 18mm 14mm;

        @bottom-left {
            content: "Agreement report";
            font-family: 'DejaVu Sans Condensed', sans-serif;
            font-size: 8pt;
            color: #4E4C59;
        }

        @bottom-right {
            content: "Page " counter(page) " of " counter(pages);
            font-family: 'DejaVu Sans Condensed', sans-serif;
            font-size: 8pt;
            color: #4E4C59;
        }
    }

    * {
        box-sizing: border-box;
    }

    html,
    body {
        margin: 0;
        padding: 0;
        color: #000E2F;
        background: #ffffff;
        font-family: 'DejaVu Sans Condensed', sans-serif;
        font-size: 11pt;
        line-height: 1.4;
    }

    @include('reports.pdf.shared-styles')
</style>
