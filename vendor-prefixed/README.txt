Bundled libraries (used only for the SFTP destination)

- phpseclib 3.0.58 - https://github.com/phpseclib/phpseclib - MIT license (phpseclib/LICENSE)
- constant_time_encoding 3.1.4 - https://github.com/paragonie/constant_time_encoding - MIT license (constant-time-encoding/LICENSE.txt)

Only the PHP source files are kept. The namespaces are prefixed with VEFBR_Vendor so that they cannot
conflict with another plugin that bundles the same libraries (automated rename, no other change to the code
except the same prefix in the code strings of Crypt/Common/SymmetricKey.php). The libraries are loaded only
when an SFTP connection is made.

No eval() remains in the bundled code. Changes made for that (behaviour is the same, only the way the code is built differs):
- Crypt/Common/SymmetricKey.php: the engine that generated its own PHP code (ENGINE_EVAL) is switched off, so the library uses its
  regular internal engine when neither OpenSSL nor libsodium can be used; the code generator now only throws an exception.
- Math/BigInteger/Engines/PHP/DefaultEngine.php now extends the existing Reductions/Barrett.php, and the two EvalBarrett.php
  files (BCMath and PHP) were removed.
- Math/BigInteger/Engines/Engine.php: createRecurringModuloFunction() returns a plain closure.
- Common/Functions/Strings.php: bits to integer uses bindec() instead of eval.

One more change: Crypt/Random.php keeps only the call to random_bytes(); the pure-PHP fallback of the library (which
read the request variables and started a session) was removed, because PHP 8.3 always provides random_bytes().
