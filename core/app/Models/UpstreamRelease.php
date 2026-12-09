<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * What an upstream project last published, as Fleet reported it. The control plane never asks upstream itself.
 *
 * @property string $name
 * @property string $version
 * @property ?string $reference
 * @property string $source_url
 * @property CarbonImmutable $released_at
 * @property CarbonImmutable $checked_at
 */
class UpstreamRelease extends Model
{
    public const NAMES = ['crs' => 'OWASP rules', 'modsecurity' => 'Rule engine (ModSecurity)', 'clamav' => 'Scanner (ClamAV)'];

    public const REPOSITORIES = ['crs' => 'coreruleset/coreruleset', 'modsecurity' => 'owasp-modsecurity/ModSecurity', 'clamav' => 'Cisco-Talos/clamav'];

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'name';

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['released_at' => 'immutable_datetime', 'checked_at' => 'immutable_datetime'];
    }
}
