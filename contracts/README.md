# Helper contract

How the web app and the desktop helper work together. Both read the JSON Schemas in this folder, and neither imports code from the other.

## Schemas

`helper-tasks/<type>/v<version>/input.json` and `result.json`, in JSON Schema 2020-12. A change that an older helper or a waiting task would not fit is a new version in a new folder. Keep the old folder while tasks of that version may exist. An accepted input or result is always a JSON object.

`ai_check` asks a harmless question, to show that the helper and the person's AI work.

## API

Base path `/api/helper/v1`. Every request is a `POST` with a JSON body, `Accept: application/json` and `Authorization: Bearer <helper token>`. The token sees only the tasks of the person it belongs to.

| Path                    | Body                             | Answer                                                               |
| ----------------------- | -------------------------------- | -------------------------------------------------------------------- |
| `tasks/next`            | `capabilities`, `versions`       | `task`, or `null` when there is nothing to do                        |
| `tasks/{id}/renew`      | `attempt`                        | `lease_seconds`, `lease_expires_at`                                  |
| `tasks/{id}/submission` | `attempt`                        | The same. Ask right before submitting anything, and only then submit |
| `tasks/{id}/result`     | `attempt`, `result`              | `state`, `error_code`                                                |
| `tasks/{id}/stop`       | `attempt`, `state`, `error_code` | `state`, `error_code`                                                |

- `capabilities` lists what the helper can use right now: `ai`, `browser`. `versions` lists the versions it knows of each type, such as `{"ai_check": [1]}`. It only receives tasks that fit both.
- A task has `id`, `type`, `version`, `capability`, `attempt`, `input`, `lease_seconds` and `lease_expires_at`. Send its `attempt` with every request about it. Count the lease with `lease_seconds`, because the two clocks may differ, and renew well before it ends.
- `stop` gives the task up. `state` is `queued` to let it run again, `failed`, or `waiting_for_user` when the person has to do something first. `error_code` is a code such as `signed_out`, in lower case with underscores. Never send a message, which could quote personal data. The answer has the state the task really got.

| Status | Meaning                                                                                                      |
| ------ | ------------------------------------------------------------------------------------------------------------ |
| 401    | The helper is not linked, or no longer                                                                       |
| 403    | The person may no longer use the app                                                                         |
| 404    | No such task for this person                                                                                 |
| 409    | The helper does not hold the task: it was cancelled, expired or finished. Stop working on it, submit nothing |
| 422    | With `state`, the result was invalid and the task failed. With `errors`, the request was malformed           |
| 429    | Too many requests. Wait for `Retry-After`                                                                    |
| 5xx    | Nothing changed. Send the same request again                                                                 |

Sending the same result again is safe: it answers 200 and counts once.

## States

| From               | To                 | When                                                                                  |
| ------------------ | ------------------ | ------------------------------------------------------------------------------------- |
| `queued`           | `running`          | A helper takes it                                                                     |
| `queued`           | `cancelled`        | The person cancels, its type is switched off, or it waited until its data was deleted |
| `running`          | `succeeded`        | A valid result arrives in time                                                        |
| `running`          | `failed`           | The result is invalid, the helper gives up, or it was the last attempt                |
| `running`          | `queued`           | The lease ends or the helper gives it back, with attempts left and nothing submitted  |
| `running`          | `waiting_for_user` | The helper needs the person, or it stopped when something may have been submitted     |
| `running`          | `cancelled`        | The person cancels, or its type is switched off                                       |
| `waiting_for_user` | `queued`           | The person retries                                                                    |
| `waiting_for_user` | `cancelled`        | The person cancels                                                                    |
| `failed`           | `queued`           | The person retries                                                                    |

`succeeded` and `cancelled` are final. After a yes to `submission`, a task never returns to the queue unless the person says so.
