<?php
declare(strict_types=1);

// Exercise the controller and the rendered panels. The doubles expose metadata only.
define('PATIENT_HISTORY_FIXTURE', true);
require __DIR__.'/../standalone/PatientDocuments.php';
$count = 0;
function expectFile(bool $ok, string $reason): void
{
    global $count;
    if (!$ok) throw new RuntimeException($reason);
    ++$count;
}

function previewTags(string $html, ?int $fileId): void
{
    $dom = new DOMDocument();
    $dom->loadHTML('<meta charset="utf-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
    $images = $dom->getElementsByTagName('img');
    expectFile($images->length === ($fileId === null ? 0 : 1), 'Only the requested preview should be rendered');
    if ($fileId === null) return;
    $image = $images->item(0);
    expectFile($image->getAttribute('src') === base_url('file/inline/'.$fileId), 'Authorized preview URL');
    expectFile($image->getAttribute('alt') === 'Test '.$fileId.' "<img onerror=bad>"', 'Escaped name');
    expectFile($image->getAttribute('loading') === 'lazy' && $image->getAttribute('decoding') === 'async', 'Deferred image');
}

foreach (['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp', 'image/svg+xml', 'image/bmp', 'text/html', 'application/pdf', ''] as $mime) {
    $raster = in_array($mime, ['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp'], true);
    $base = ['entity_type'=>'patient', 'entity_id'=>101, 'purpose'=>'attachment', 'clinic_id'=>1,
        'mime_type'=>$mime, 'category'=>'TMJ CT', 'file_size'=>4194304, 'notes'=>''];
    $files = new DocumentRows([
        ['id'=>92, 'created_at'=>'2026-12-06', 'original_name'=>'Test 92 "<img onerror=bad>"'] + $base,
        ['id'=>93, 'created_at'=>'2026-12-09', 'original_name'=>'Test 93 "<img onerror=bad>"'] + $base,
        ['id'=>94, 'created_at'=>'2026-12-11', 'original_name'=>'Other clinic', 'clinic_id'=>2] + $base,
        ['id'=>95, 'created_at'=>'2026-12-12', 'original_name'=>'Other patient', 'entity_id'=>102] + $base,
    ]);
    $controller = new DocumentController($files, new DocumentRows([]), true);
    foreach ([null, '92', '94', '95', '92bad', ['92']] as $selected) {
        $permissionMode = 'none';
        $controller->query = ['tab'=>'attachments','attachment_id'=>$selected];
        $data = $controller->read(101);
        $permissionMode = 'history-view';
        $viewer = view('patient/partials/workspace_attachments', $data);
        expectFile(!str_contains($viewer, 'Other patient') && !str_contains($viewer, 'Other clinic'), 'Scoped files only');
        expectFile(!str_contains($viewer, '<form') && !str_contains($viewer, 'data-remove-file'), 'View-only access');
        $id = match ($selected) { null => 93, '92' => 92, default => null };
        previewTags($viewer, $raster ? $id : null);
        expectFile(str_contains($viewer, esc(lang('UI.attachmentNotHere'))) === ($id === null), 'No substitute for a missing file');
        expectFile(!str_contains($viewer, 'data:image/') && strlen($viewer) < 32000, 'Never embed clinical bytes');
        if ($selected !== null) continue;
        $data['patient'] += ['notes'=>''];
        $details = view('patient/partials/workspace_details', $data + [
            'patientContextReturnTo'=>'patient/101', 'latestImagingAttachment'=>$data['latest_imaging_attachment'],
            'latestImagingPreviewSrc'=>$data['latest_imaging_preview_src'],
            'patientFileFacts'=>[],
            'hasStructuredMedicalAlerts'=>false, 'snapshotPreviewRows'=>[],
        ]);
        previewTags($details, $raster ? 93 : null);
        $permissionMode = 'all';
        $redirectDraft = ['category'=>'TMJ CT', 'notes'=>'Other form notes'];
        $draft = ['category'=>'Intraoral Photos', 'notes'=>'File & صورة'];
        $editor = view('patient/partials/workspace_attachments', [
            'attachment_result'=>['success'=>false, 'message'=>'Rejected', 'draft'=>$draft],
        ] + $data);
        expectFile(!str_contains($editor, 'Other form notes'), 'Profile notes must never enter an upload');
        expectFile(str_contains($editor, 'File &amp; صورة') && str_contains($editor, 'value="Intraoral Photos" selected'), 'Recover this upload only');
        unset($redirectDraft);
    }
    expectFile(count($files->reads) === 6, 'One attachment metadata read per page');
}
echo "$locale $count rendered patient file checks\n";
