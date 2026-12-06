# Guarded non-strict matched mutation — verification inventory

This is a verification map for the Unreleased D1 addition, not a separate runtime contract or a release qualification. The [Package Reference](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#guarded-non-strict-matched-identity-mutation-unreleased) and [DEC-047](../decisions/DEC-047-guarded-non-strict-matched-mutation.md) own the contract. Exact-head results and unresolved gates belong in the implementation PR.

| Concern | Executable evidence |
| --- | --- |
| Factory visibility, signature, fresh independent one-shot instances, initial receipt | `tests/Unit/Transaction/Repository/GuardedNonStrictMatchedMutationTest.php` |
| Precreate-before-UPDATE ordering; no SQL between released UPDATE and diagnostic; zero-only, lossless count, EOF and cursor proof | Same Unit class, scripted driver fault injection (not real transport-fault evidence) |
| Prepare, execute, fetch and close Throwable/false failures; original failure and driver diagnostics; no control after uncertain cursor/transport | Same Unit class and existing `MatchedMutationExecutionTest.php` |
| Receipt secrecy on counted diagnostic failure | `tests/Unit/Transaction/Repository/MatchedMutationIdentitySecrecyTest.php` |
| Original-mode success, no-op and no-match; PDO and Pdo\Mysql, native/emulated, buffered/unbuffered, FOUND_ROWS, Exception/Silent/Warning, Owned and Host READ COMMITTED/REPEATABLE READ | `tests/Integration/Transaction/GuardedNonStrictMatchedMutationIntegrationTest.php`, real MySQL and MariaDB |
| Overflow, truncation, NULL, wrong type, Host-local undo and preserved prior work | Same Integration class |
| Stale warning attribution; legitimate counted rounding; notes hidden by sql_notes=0; zero retained messages at max_error_count=0 | Same Integration class; disposable admin fixture sets the server default before a fresh ordinary-user connection, restores it afterward, and grants no new privilege |
| Default and legacy non-strict refusal, strict behavior, consumed attempt and claim reuse | New Unit/Integration classes plus existing `SafeMatchedMutationPublicApiTest.php`, `SafeMatchedIdentityPublicApiTest.php`, matched-mutation Unit and Integration coverage |
| Published signatures, parameter names/defaults, enums, DTO/JSON, exception and dependency contracts | Existing Unit and Regression suites; published runtime delta is limited to the new public factory and opt-in internals |
| Setup failure after CREATE, ownership-gated acknowledged cleanup and first-error precedence | `tests/Regression/Examples/GuardedNonStrictExampleLifecycleTest.php`, executing the example lifecycle with test-owned PDOs and the real shared cleanup helper |
| Basic automatic ownership; Professional explicit JoinHost; immediate receipt, pending vs durable, confirmed local undo and first-error preservation | `examples/guarded_non_strict_matched_identity_usage.php`, registered in `scripts/examples-smoke.php` and the independent installed-consumer example list |

The development RED run demonstrated the absent factory/non-strict refusal before implementation. Real-engine focused GREEN runs exercise the new path; full Unit, Regression, static checks and the existing CI matrix remain required on the final candidate. Fault injection is explicitly a scripted safety test, not a claim that a physical network fault was reproduced.

Fresh Full Lead Re-Review and Owner acceptance must confirm the additive `NON_BREAKING` classification against immutable `1.0.0` and `1.1.0` contracts. Nothing in this inventory supersedes DEC-037/045, changes a published release, authorizes D2/D3 or consumer adoption, or lifts a HOLD.
