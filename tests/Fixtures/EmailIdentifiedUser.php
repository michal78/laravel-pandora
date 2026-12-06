<?php

declare(strict_types=1);

namespace Pandora\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A host user whose auth identifier is not its primary key.
 *
 * Legal in Laravel, and the case where `getAuthIdentifier()` and `getKey()`
 * disagree -- which is how two parts of Pandora once disagreed about who owns
 * a run.
 */
final class EmailIdentifiedUser extends Authenticatable
{
    protected $table = 'users';

    /** @var list<string> */
    protected $fillable = ['name', 'email', 'password'];

    public function getAuthIdentifierName(): string
    {
        return 'email';
    }
}
