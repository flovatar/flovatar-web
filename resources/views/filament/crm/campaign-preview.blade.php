@php
    /** @var \App\Models\Crm\Campaign $record */
    $record = $getRecord();
    $sample = new \App\Models\Crm\Contact(['email' => 'preview@example.com', 'first_name' => 'Alex', 'last_name' => 'Example']);
    $payload = app(\App\Services\Crm\MessageBuilder::class)->build($record, $sample, null, test: true);
    $previewHtml = app(\App\Services\Crm\PreviewFonts::class)->inline($payload['html']);
@endphp
<div>
    <p style="font-size:12px;opacity:.7;margin:0 0 8px">Preview with a sample recipient (scripts disabled; images load from their hosts).</p>
    <iframe sandbox="" referrerpolicy="no-referrer" title="Email preview" srcdoc="{{ $previewHtml }}"
            style="width:100%;max-width:680px;height:720px;border:1px solid rgba(128,128,128,.35);border-radius:8px;background:#fff"></iframe>
</div>
