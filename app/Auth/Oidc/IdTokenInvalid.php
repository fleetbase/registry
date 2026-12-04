<?php

namespace App\Auth\Oidc;

use RuntimeException;

/**
 * An OpenID Connect sign-in the registry could not verify: a bad signature, the wrong issuer,
 * audience or nonce, an expired token, or a provider whose metadata does not add up.
 */
class IdTokenInvalid extends RuntimeException {}
