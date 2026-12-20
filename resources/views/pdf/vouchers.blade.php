<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>Fee Vouchers</title>
<style>
    @page { margin: 18px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #222; }
    table.copies { width: 100%; border-collapse: collapse; }
    table.copies > tbody > tr > td { width: 33.33%; vertical-align: top; padding: 0 6px; border-right: 1px dashed #999; }
    table.copies > tbody > tr > td:last-child { border-right: none; }
    .copy-label { text-align: right; font-size: 8px; font-weight: bold; text-transform: uppercase; color: #555; }
    .school { text-align: center; margin-bottom: 6px; }
    .school h2 { margin: 0; font-size: 14px; }
    .school p { margin: 1px 0; font-size: 8.5px; }
    table.info, table.items { width: 100%; border-collapse: collapse; margin-top: 6px; }
    table.info td { padding: 2px 3px; }
    table.info td.k { color: #555; width: 38%; }
    table.items th, table.items td { border: 1px solid #555; padding: 3px; }
    table.items th { background: #eee; text-align: left; }
    .num { text-align: right; }
    .total td { font-weight: bold; background: #f5f5f5; }
    .due { margin-top: 6px; padding: 4px; border: 1px solid #333; text-align: center; font-weight: bold; }
    .sign { margin-top: 26px; display: table; width: 100%; font-size: 8.5px; }
    .sign div { display: table-cell; text-align: center; }
    .sign span { border-top: 1px solid #333; padding: 0 12px; }
    .page { page-break-after: always; }
    .page:last-child { page-break-after: auto; }
</style>
</head>
<body>
@foreach ($vouchers as $v)
    <div class="page">
        @include('pdf.partials.voucher-copies', ['invoice' => $v['invoice'], 'previousDue' => $v['previousDue']])
    </div>
@endforeach
</body>
</html>
