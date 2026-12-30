<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A CIDB receipt on a green card payment request, uploaded by staff once they paid CIDB with the money transferred to them
 * (PaymentRequest::addProof()). Finance open it. Staff delete their own, a Super Admin any.
 */
class PaymentRequestFile extends Model
{
    protected $guarded = [];

    /** What can be uploaded, by extension. */
    public const TYPES = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];

    public const MAX_KB = 10240;

    public function paymentRequest(): BelongsTo
    {
        return $this->belongsTo(PaymentRequest::class);
    }

    /** Keep $file on $request, under the name it was uploaded with. */
    public static function store(PaymentRequest $request, UploadedFile $file, User $by): self
    {
        return $request->files()->create([
            'file_name' => $file->getClientOriginalName(),
            'size' => $file->getSize(),
            'path' => $file->store("payment-request-receipts/{$request->id}"),
            'uploaded_by' => $by->name,
            'uploaded_by_id' => $by->id,
        ]);
    }

    public function canBeDeletedBy(User $user): bool
    {
        return $user->isSuperAdmin() || ($user->canEdit($this->paymentRequest->module()) && $this->uploaded_by_id === $user->id);
    }

    /** The file, its download kept in the Activity Logs. */
    public function download(): StreamedResponse
    {
        abort_unless(Storage::exists($this->path), 404);
        ActivityLog::recordDownload('downloaded', "Receipt: {$this->file_name}", $this);

        return Storage::download($this->path, $this->file_name);
    }
}
