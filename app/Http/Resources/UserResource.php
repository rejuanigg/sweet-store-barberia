<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            "id"=>$this->id,
            "name"=>$this->name,
            "email"=>$this->email,
            "role"=>$this->role,
            "business_id"=>$this->business_id,
            "shop_id"=>$this->shop_id,
            "is_available"=>$this->is_available,
            "phone"=>$this->phone,
            // Barbería del personal (owner, gerente, barbero): el frontend la usa para vestir el sitio.
            "brand"=>$this->when(
                in_array($this->role, ["owner", "manager", "employed"], true),
                fn () => ($b = $this->resolveBusiness()) ? ["id" => $b->id, "name" => $b->name] + $b->branding() : null
            )
        ];
    }
}
