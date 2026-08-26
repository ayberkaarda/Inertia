"""Marks `tests` as a real package.

Without it, pytest imports `tests/conftest.py` as a top-level module named
`conftest` while a test module doing `from tests.conftest import ...` imports
a SECOND copy under a different name. conftest here has import-time side
effects (it installs a signing TestClient), and running them twice made the
second copy capture the already-patched class as the "original" - so the
"unsigned" client silently signed and every 401 test passed a 200 instead.
The package marker keeps it to exactly one module object.
"""
