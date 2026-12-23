# AI assistance

I used OpenAI Codex to review the Laravel implementation, develop refresh and recovery logic, write tests, run local Docker benchmarks and prepare documentation. The work included checking the FansAPI response format, comparing stored PostgreSQL values with live counts and testing delayed or duplicated jobs.

An design replaced pending tokens after 15 minutes. Under a sustained backlog this could invalidate every queued attempt. Recovery now preserves ownership.

The tests simulate replay and overlap. They do not verify a real worker crash, a multi-server outage, provider capacity or sustained production throughput. The two-account benchmark uses simulated upstream responses.
