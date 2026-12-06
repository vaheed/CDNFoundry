<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DnsDeploymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            // A deployment outlives the rows it points at while a retirement or a cluster removal finishes.
            'domain' => ['id' => $this->resource->domain_id, 'name' => $this->domain?->name],
            'cluster' => ['id' => $this->resource->dns_cluster_id, 'name' => $this->cluster?->name, 'location' => $this->cluster?->location],
            'desired_revision' => $this->desired_revision,
            'deployed_revision' => $this->deployed_revision,
            'status' => $this->status,
            // platform or customer_content: a rejection of the zone's content is the domain owner's to fix.
            'failure_class' => $this->when($this->resource->status === 'failed', $this->resource->failure_class ?? 'platform'),
            'last_error' => $this->when($request->user()?->isAdmin() === true, $this->last_error),
            'attempts' => $this->attempts,
            'last_attempted_at' => $this->last_attempted_at?->toIso8601String(),
            'deployed_at' => $this->deployed_at?->toIso8601String(),
            'tombstone' => $this->tombstone,
            'deprovisioned_at' => $this->deprovisioned_at?->toIso8601String(),
        ];
    }
}
