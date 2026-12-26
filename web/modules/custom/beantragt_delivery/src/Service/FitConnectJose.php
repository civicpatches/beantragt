<?php

declare(strict_types=1);

namespace Drupal\beantragt_delivery\Service;

use Jose\Component\Core\JWK;
use Jose\Component\Encryption\JWE;
use Jose\Component\Encryption\JWEDecrypter;
use Jose\Component\KeyManagement\JWKFactory;

/**
 * Bridges jwt-library 4.2 and 4.3 until the minimum version reaches 4.3.
 *
 * @internal
 */
final class FitConnectJose {

  /**
   * Generates an RSA key with the caller's exact size and key metadata.
   */
  public static function rsa(int $bits, array $parameters): JWK {
    $generate = method_exists(JWKFactory::class, 'rsa')
      ? [new JWKFactory(), 'rsa']
      : [JWKFactory::class, 'createRSAKey'];
    return $generate($bits, $parameters);
  }

  /**
   * Replaces the compact JWE only after successful decryption.
   */
  public static function decrypt(JWEDecrypter $decrypter, JWE &$jwe, JWK $key): bool {
    if (!method_exists($decrypter, 'decrypt')) {
      $legacy = [$decrypter, 'decryptUsingKey'];
      return $legacy($jwe, $key, 0);
    }
    $result = $decrypter->decrypt($jwe, $key, 0);
    if (!$result->isDecrypted()) {
      return FALSE;
    }
    $jwe = $result->getJwe();
    return TRUE;
  }

}
