<?php

/*
|--------------------------------------------------------------------------
| Sprint Vault (Dropbox)
|--------------------------------------------------------------------------
|
| Vault capacity, audit and housekeeping settings. Everything here used to be
| either hard-coded in DropboxController or simply missing:
|
|  - the only limit was a per-file 10 MB validation rule; no aggregate cap
|    existed anywhere in the project (docs/AUDIT.md C-2),
|  - there was no audit trail at all (C-3),
|  - physical files were never reclaimed when a sprint was deleted (C-4).
|
| The numbers below are deliberately conservative: the vault lives on the
| application container's local disk, not on object storage, so the total
| footprint has to stay within something a small VPS can hold.
|
*/

return [

    /*
    | Per-file ceiling in kilobytes. Mirrors the value that used to be inlined
    | in DropboxController's `max:10240` validation rule; kept here so the
    | per-file and aggregate limits are read from one place.
    */
    'max_file_size_kb' => (int) env('VAULT_MAX_FILE_SIZE_KB', 10240),

    'quota' => [

        /*
        | Total bytes a single sprint's vault may hold.
        |
        | 500 MB = 50 files at the 10 MB per-file ceiling. A sprint is a
        | time-boxed unit of work whose vault holds working documents
        | (specs, mockups, exports), not media libraries, so 50 max-size
        | attachments is generous while still bounding the worst case: a
        | project with 40 sprints stays under 20 GB even if every vault is
        | filled to the brim.
        */
        'sprint_bytes' => (int) env('VAULT_SPRINT_QUOTA_BYTES', 500 * 1024 * 1024),

        /*
        | Total bytes ONE user may hold inside ONE sprint's vault.
        |
        | The sprint quota alone is a shared resource: without this, a single
        | careless (or compromised) member could consume the whole sprint
        | budget and lock out every teammate. 100 MB is a fifth of the sprint
        | cap, so at least five distinct uploaders are needed before the
        | sprint limit can be reached, and any single account can waste at
        | most 20% of it.
        |
        | The scope is per-sprint rather than global on purpose: the sprint is
        | the tenancy boundary of this feature (SprintFilePolicy grants access
        | per sprint), and a per-sprint sum is answerable in the same single
        | aggregate query as the sprint total.
        */
        'user_bytes' => (int) env('VAULT_USER_QUOTA_BYTES', 100 * 1024 * 1024),
    ],

    'audit' => [

        /*
        | Whether successful downloads are recorded.
        |
        | Enabled by default. Uploads and deletes alone answer "who put this
        | here" but say nothing about who READ the data, and exfiltration is
        | the vault's primary threat model (these files were world-readable
        | until the C-1 fix). The volume objection is real but bounded: the
        | download route is rate limited to 30 requests/minute per user, and
        | an audit row is ~200 bytes, so even a pathological day of 10k
        | downloads costs ~2 MB. The switch exists so an operator who decides
        | the noise is not worth it can turn reads off without touching code.
        */
        'log_downloads' => (bool) env('VAULT_AUDIT_DOWNLOADS', true),

        /*
        | User-Agent is attacker-controlled free text; truncate before storing.
        */
        'user_agent_max_length' => 512,
    ],

    'orphan_sweep' => [

        /*
        | Files younger than this are never reported as orphans.
        |
        | An upload writes the physical file BEFORE the sprint_files row is
        | committed. A sweeper racing that window would flag a perfectly
        | legitimate file. One hour is far longer than any request can live.
        */
        'min_age_minutes' => (int) env('VAULT_ORPHAN_MIN_AGE_MINUTES', 60),

        /*
        | How many disk paths are resolved against the database per query.
        */
        'chunk_size' => 500,

        /*
        | How many orphan paths are echoed into the report line.
        */
        'report_sample' => 20,
    ],

];
