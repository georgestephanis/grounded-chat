# Review notes

Known issues and limits, per the monorepo convention. Update when fixed.

- **Retrieval is keyword-only.** No stemming or synonyms ("sleeping" won't find "sleep"). Planned: an optional embeddings-backed search in the source contract.
- **Grounding isn't guaranteed.** The prompt restricts answers to the numbered sources, but smaller models can still add an unsupported sentence. Test with the model you'll use.
- **Access control is the source's job.** A source's `search` must only return what the current user can read; results are sent to the model verbatim.
- **Rate limit is per hour via transients**, keyed by user ID or hashed IP. Not atomic under heavy concurrency; fine as an abuse brake, not a quota.
- **Committed build.** `build/` is generated from `src/` by `npm run build` and committed, so sites can use the plugin from git without Node. CI checks it matches the source.
- Security reviewed for: REST nonce on fetch, capability check via `grounded_chat_can_ask`, escaped render output, answers inserted as `textContent` only.
