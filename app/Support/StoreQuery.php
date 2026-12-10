<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;

class StoreQuery extends Builder
{
    public int $ownerId;

    public function insert(array $values): bool
    {
        if ($values === []) {
            return true;
        }
        if (! is_array(reset($values))) {
            $values['owner_id'] = $this->ownerId;
        } else {
            foreach ($values as &$row) {
                $row['owner_id'] = $this->ownerId;
            }
            unset($row);
        }

        return parent::insert($values);
    }

    public function insertGetId(array $values, $sequence = null): int
    {
        $values['owner_id'] = $this->ownerId;

        return (int) parent::insertGetId($values, $sequence);
    }
}
