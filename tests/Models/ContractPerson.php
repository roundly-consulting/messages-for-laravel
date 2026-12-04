<?php

declare(strict_types=1);

namespace RoundlyConsulting\Messages\Tests\Models;

use Illuminate\Database\Eloquent\Model;
use RoundlyConsulting\Messages\Concerns\HasMessaging;
use RoundlyConsulting\Messages\Interfaces\ParticipatesInMessaging;

/**
 * @property string|null $name
 *
 * The contract fixtures' participant: what the Rust twin's test renderer gives a `person`
 * reference — its key, its morph type and its (nullable) name.
 */
class ContractPerson extends Model implements ParticipatesInMessaging
{
    use HasMessaging;

    protected $table = 'people';

    protected $guarded = [];

    public $timestamps = false;

    /** @return array<string, mixed> */
    public function participateAs(): array
    {
        return [
            'id' => $this->getKey(),
            'type' => $this->getMorphClass(),
            'name' => $this->name,
        ];
    }
}
