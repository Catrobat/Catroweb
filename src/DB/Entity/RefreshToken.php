<?php

declare(strict_types=1);

namespace App\DB\Entity;

use Doctrine\ORM\Mapping as ORM;
use Gesdinet\JWTRefreshTokenBundle\Entity\RefreshToken as BaseRefreshToken;

#[ORM\Table('refresh_tokens')]
#[ORM\Index(name: 'refresh_token_username_idx', columns: ['username'])]
#[ORM\Entity]
class RefreshToken extends BaseRefreshToken
{
}
