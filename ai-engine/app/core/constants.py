"""Values that are part of the wire contract or the service identity.

`ENGINE_NAME` is echoed verbatim in every successful /api/recommend-user
response body. It is a CONTRACT string, not a description - changing it
changes the response bytes. `ENGINE_VERSION` is the version of this
service's code and is only reported by /healthz.
"""

from __future__ import annotations

# Echoed as the `engine` field of the recommendation envelope. Frozen.
ENGINE_NAME = "Advanced NLP TF-IDF + Direct Hit Booster"

# Reported by /healthz. Faz 3A = structural refactor, scoring untouched.
ENGINE_VERSION = "3a.0"

# Paths that are reachable without an HMAC signature.
UNSIGNED_PATHS = frozenset(
    {
        "/healthz",
        "/docs",
        "/docs/oauth2-redirect",
        "/redoc",
        "/openapi.json",
    }
)

# Header names of the signing protocol (see docs/MATCHING.md).
TIMESTAMP_HEADER = "x-timestamp"
SIGNATURE_HEADER = "x-signature"
REQUEST_ID_HEADER = "x-request-id"

# Prefix of the X-Signature value: "sha256=<hex>".
SIGNATURE_PREFIX = "sha256="
