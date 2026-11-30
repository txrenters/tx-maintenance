<?php

namespace App\Services;

use App\Models\WorkOrderDocuments;
use App\Services\Images\WorkOrderDocumentRotator;
use Illuminate\Http\Response;

/**
 * Streams a PropertyWare-synced work order document. The bytes are not stored
 * locally, so they are fetched from PropertyWare on every view. Shared by the
 * staff Attachments tab and the tenant portal; each caller decides first who
 * may see the document.
 */
class WorkOrderDocumentResponder
{
    public function __construct(private PropertyWareService $propertyWareService, private WorkOrderDocumentRotator $rotator) {}

    public function respond(WorkOrderDocuments $workOrderDocument): Response
    {
        $file = $this->propertyWareService->downloadDocument($workOrderDocument->propertyware_id);

        if (! $file) {
            abort(404, 'Document is not available from PropertyWare.');
        }

        // The mime comes from PropertyWare (external), so allowlist it: render known
        // safe types inline, force anything else to download as an opaque blob, and
        // never sniff. This prevents serving attacker-controlled HTML/JS inline.
        $inlineMimes = ['application/pdf', 'image/png', 'image/jpeg', 'image/gif'];

        // PropertyWare appends charset parameters and reports octet-stream even for
        // PDFs, which used to force a download and break the in-app preview. Normalize
        // the header, and only when PW gives a meaningless generic type fall back to
        // the stored file extension — still restricted to the same inline allowlist,
        // so a document PW explicitly reports as e.g. text/html is never rendered.
        $reported = strtolower(trim(explode(';', (string) $file['mime'])[0]));
        $genericMimes = ['', 'application/octet-stream', 'binary/octet-stream', 'application/binary', 'application/download', 'application/force-download'];

        $mime = 'application/octet-stream';
        if (in_array($reported, $inlineMimes, true)) {
            $mime = $reported;
        } elseif (in_array($reported, $genericMimes, true)) {
            $mime = match (strtolower(pathinfo((string) $workOrderDocument->file_name, PATHINFO_EXTENSION))) {
                'pdf' => 'application/pdf',
                'png' => 'image/png',
                'jpg', 'jpeg' => 'image/jpeg',
                'gif' => 'image/gif',
                default => 'application/octet-stream',
            };
        }

        $disposition = $mime === 'application/octet-stream' ? 'attachment' : 'inline';

        // A remembered turn is applied on the way out, so the tile, the viewer
        // and the download all show the photo the way staff left it.
        $content = $file['content'];

        if (str_starts_with($mime, 'image/') && $workOrderDocument->rotation) {
            $content = $this->rotator->apply((string) $content, (int) $workOrderDocument->rotation);
        }

        // The filename is external (PropertyWare). Strip path separators and any
        // control/quote characters so it can't break out of the header or inject one.
        $fileName = preg_replace('/[\x00-\x1f"\\\\\/]/', '', basename($workOrderDocument->file_name ?: 'document'));
        $fileName = $fileName !== '' ? $fileName : 'document';

        return response($content, 200)
            ->header('Content-Type', $mime)
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('Content-Disposition', $disposition.'; filename="'.$fileName.'"');
    }
}
