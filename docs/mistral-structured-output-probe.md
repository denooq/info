# Mistral structured output probe

Date: 2026-11-30. Model: `mistral-small-2603`.

## Isolated requests without documents

Earlier synthetic requests confirmed that the model accepted a minimal strict JSON Schema and the mapper's small `{mappingJson: string}` envelope. A request with the complete dynamic graph schema was rejected with HTTP 400. That experiment did not isolate a particular unsupported schema keyword.

## Real-corpus diagnostic

With the reference CPT corpus, Mistral OCR completed for 10 files / 19 pages. The first mapping implementation wrapped the graph result as a JSON string inside `mappingJson`. A diagnostic request for the first planned source window (155,705 serialized request bytes, one call, no repair) returned a wrapper that PHP could parse, but whose `mappingJson` value was invalid JSON (`JSON_ERROR_SYNTAX`, code 4). The backend therefore applied zero mapping candidates. Earlier attempts on the first two windows also failed this same nested decoding stage. No raw model output, OCR text, or document values are recorded here.

This identified a protocol weakness in the nested string format. Production mapping now uses Mistral JSON Mode (`response_format: {"type":"json_object"}`) and asks the model to return `graph-mapping-v2` directly. The first direct-JSON live request parsed the response mode but stopped at the application cap of 16,000 completion tokens (`finish_reason=length`); no candidate was applied. The backend had requested long `searchedSourceIds` lists repeatedly for each result. The prompt now leaves that array empty and the backend binds the current window's source IDs after receiving the result, then performs the same full local validation.

The full CPT evaluation recognized 10 files / 19 pages and made three mapping calls (two repair attempts) with prompt v2.6.0, but applied zero candidates and matched 0/12 control values. Aggregate usage was 119,750 prompt tokens and 8,874 completion tokens. Safe diagnostics showed a missing `unit` property at `results[32].values[0]`. After protocol defaults were added, a single-window request returned an unsupported status value at `results[2].status`; it also applied zero candidates. Backend handling now supplies null only for omitted unit/currency metadata and derives `found`/`conflict` only from present candidates; an invalid status without candidates remains `incomplete`. Evidence, graph IDs, field IDs, and canonical values are still required and checked locally. A subsequent transport error and a deliberate bounded retry both had unknown outcomes (the retry timed out at the tool host); neither is counted as a successful check. No further paid calls were made. These runs do not demonstrate successful AI mapping.

## Session snapshot supplied on 2026-12-01

The uploaded session shows OCR completed for 4/4 files, then all four graph-mapping windows were rejected by local contract validation after 12 Mistral calls including 8 repair attempts. No AI candidates were applied. The visible failure paths identify extra properties on two `results` entries, an `evidence` type mismatch in another, and a `graphId` type mismatch in the last. The older snapshot does not include the names of extra properties or JSON expected/actual types. No document text, OCR, names, or extracted values are reproduced here.

The session supplied after v2.8.0 still had zero accepted candidates. OCR completed for four files; all four mapping windows failed local validation after 12 calls and 8 repairs. Safe diagnostics identified an invalid fieldId enum, a schemaVersion const mismatch, an object where warnings require strings, and an additional nested `items` property in a result. No raw response, document text, citation, or extracted value is copied here.

Prompt v2.9.0 asks for the exact protocol fields. Backend normalization now fills the server-owned schema version, filters non-string warnings, maps a field identifier only when the graph binding is uniquely determined or exactly matches its registry ID/key/label, and promotes only canonical evidence-bearing goods records from the known nested `results[].items` shape. Values and citations remain untouched and must pass the full local contract and evidence verification. These changes have not been validated against a fresh live Mistral response; the v2.9.0 run remains an acceptance requirement, not a demonstrated success.

## Latest supplied session snapshot before v2.10.0

The 2026-12-01 session snapshot reports OCR recognized all four attached documents, then the four mapping windows ended with validation errors and applied no candidates (`draft.sourceLines` is empty). The reported 24 calls / 16 repairs are session totals and may include more than one explicit mapping run. The safe error paths include an unbound `fieldId`, a null `rawValue`, an unexpected `ruleSource` property, and one semantic/contract rejection without a field-level path. This confirms the model was reached; the visible blank sender and other fields were caused by response validation rejecting each whole window, not by an OCR or frontend status that simply had not finished.

Prompt v2.10.0 explicitly omits `ruleSource`. Backend-owned `sourceIds` coverage is discarded rather than trusted. After bounded correction attempts, the mapper now removes a candidate only when a safe contract path identifies it, then re-runs the full graph contract, source-ID check, literal-citation check, and canonical-value verification on the remaining response. Verified independent values remain applicable; the rejected target stays `incomplete`. An error without a safe path still rejects the entire window. Offline regression coverage was added for sender name/city surviving an unknown field binding and a null mass value. This is implementation evidence only; no fresh live Mistral run has yet verified v2.10.0.

Mistral documents JSON Mode as returning a valid JSON object and describes custom JSON Schema output separately: [JSON Mode](https://docs.mistral.ai/inference/conversations/structured-output/json-mode), [Custom Structured Outputs](https://docs.mistral.ai/inference/conversations/structured-output/custom).

## Remaining verification

The next live check should use cached OCR for one bounded source window, avoid OCR calls, and record only request/window size, response parse/contract status, retained/rejected candidate counts, and token usage. The current workspace has no PHP CLI and its Docker engine is unavailable, so this live backend check cannot run here. After one bounded window passes, continue to the full CPT and FCA acceptance runs. Until those live checks pass the OpenSpec criteria, end-to-end graph recognition remains unverified.
