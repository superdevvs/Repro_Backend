<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ShootDeliveryAttachment extends Model
{
    use SoftDeletes;

    public const CAD_ZIP = 'cad_zip';

    public const DELIVERY_PDF = 'delivery_pdf';

    public const COMMERCIAL_RELEASE_PDF = 'commercial_release_pdf';

    public const KINDS = [self::CAD_ZIP, self::DELIVERY_PDF, self::COMMERCIAL_RELEASE_PDF];

    protected $fillable = [
        'shoot_id', 'uploaded_by', 'idempotency_key', 'kind', 'filename', 'path', 'file_size', 'sha256',
    ];

    protected $casts = ['file_size' => 'integer', 'released_at' => 'datetime'];

    public function mimeType(): string
    {
        return $this->kind === self::CAD_ZIP ? 'application/zip' : 'application/pdf';
    }
}
