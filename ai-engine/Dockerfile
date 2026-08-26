# Two stages. `runtime` is the lean production image; `dev` adds the test and
# lint tooling. `dev` is LAST, so a plain `docker build` (and the compose
# service, which sets no `target`) produces the dev image - that is what makes
# `docker compose exec ai-engine pytest` work against the local stack.
# Build the production image explicitly with `--target runtime`.

FROM python:3.13-slim AS runtime

WORKDIR /app

COPY requirements.txt .

# scikit-learn / pandas / numpy pull in native extensions that can require a
# compiler when no prebuilt wheel matches the target platform; build-essential
# covers that case. Installed and removed within the same layer so the
# toolchain doesn't end up in the final image.
RUN apt-get update \
    && apt-get install -y --no-install-recommends build-essential \
    && pip install --no-cache-dir -r requirements.txt \
    && apt-get purge -y --auto-remove build-essential \
    && rm -rf /var/lib/apt/lists/*

COPY . .

EXPOSE 5000

# No --reload: this is the production command. Override in compose for dev if needed.
CMD ["uvicorn", "main:app", "--host", "0.0.0.0", "--port", "5000"]


FROM runtime AS dev

# Test/lint tooling only. Kept in a separate layer above `runtime` so the
# production image never carries pytest, ruff or mypy.
COPY requirements-dev.txt .
RUN pip install --no-cache-dir -r requirements-dev.txt
