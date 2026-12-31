<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\UserShowFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property int $show_id
 * @property string $status
 * @property bool $is_favorite
 * @property int|null $rating
 * @property Carbon|null $followed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Show $show
 */
#[Fillable(['user_id', 'show_id', 'status', 'is_favorite', 'rating', 'followed_at'])]
class UserShow extends Model
{
    /** @use HasFactory<UserShowFactory> */
    use HasFactory;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Show, $this> */
    public function show(): BelongsTo
    {
        return $this->belongsTo(Show::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_favorite' => 'boolean',
            'rating' => 'integer',
            'followed_at' => 'datetime',
        ];
    }
}
