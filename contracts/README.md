# Helper contract

How the web app and the desktop helper work together. Both read the JSON Schemas in this folder, and neither imports code from the other.

## Schemas

`helper-tasks/<type>/v<version>/input.json` and `result.json`, in JSON Schema 2020-12. A type that sends its work piece by piece also has `part.json`. A change that an older helper or a waiting task would not fit is a new version in a new folder. Keep the old folder while tasks of that version may exist. An accepted input or result is always a JSON object.

The results of AI tasks also have to fit what OpenAI accepts for structured answers: every property is in `required`, with `null` as a possible type for what may be missing, every object has `additionalProperties: false`, and a `$ref` stands alone. A test of the helper checks each of them.

- `ai_check` asks a harmless question, to show that the helper and the person's AI work.
- `assess_fit` compares the profile with what one to five jobs ask for. The AI gets `instructions` as they are, and `jobs` and `profile` marked as data. It answers for every job, by `id`, and gives no score: the web app works it out. Each requirement has a `quote`, which the web app looks for in the advert. The web app refuses a result that names a fact outside `profile`, or that is not about exactly the jobs given.
- `read_cv` finds the facts stated in a CV. The AI gets `instructions` as they are, and `cv` marked as data. Each fact has a `quote`, which the web app looks for in the CV. A month may be only a year, and what the CV does not say is `null`.
- `tailor_application` writes a CV, a letter and an email for one job. The AI gets `instructions` as they are, and `job` and `profile` marked as data. It never gets `contact`. The web app refuses a result that names a fact outside `profile` or puts a line under the wrong job. Version 2 adds two optional fields to the input: `request`, what the person asked to change, already part of `instructions`, and `previous`, the text of the newest version, which goes to the AI as data. The result is the same as in version 1.

- `linkedin_connect` opens LinkedIn in the window of the helper and waits up to ten minutes while the person signs in. The result says only whether there is a session.
- `linkedin_disconnect` deletes that session from the computer.
- `linkedin_search` reads the public job pages of LinkedIn in a window without any session. It sends each job as a part, as soon as it is read, with only what describes the job. `job` is `null` when the job is gone or its page could not be read. The result says only whether there may be more jobs than the maximum in the input.
- `linkedin_apply` fills in the application form of one job, in the window with the person's session. It writes only what is certain, and otherwise ends with `questions`. With the form complete it sends it as a part, the only one, and then ends with `review` when `submit` is `false`. When it is `true` it asks for `submission`, clicks once and ends with `sent` only if LinkedIn says so. If LinkedIn does not, stop the task: there is no result for that. The other outcomes say why there was nothing to fill in, and nothing was submitted.
- `fill_form` fills in the application form of a company, on any site but LinkedIn, and never submits it. A `submission` for it always gets 409. It writes only what is certain, leaves declarations and personal characteristics to the person, and lists what it left. The result says which questions those are and never what was written. With `filled`, `captcha` or `account_required` the window stays open for the person after the web app accepts the result, and closes when it does not. Until the person closes that window, leave `fill_form` out of `versions`, so the next one waits in the queue. `form_not_found` also stands for a form the helper does not know how to fill in.

## Linking

A helper gets its token with `POST /api/helper/v1/link`, the only request without one. The body has `code`, which the person copies from the web app, `name`, the name of the computer, and `version`, the version of the helper such as `0.1.0`. The answer is 201 with `token`, shown only once. A code works once and for ten minutes. Case, spaces and hyphens do not matter.

| Status | Meaning                                                                                          |
| ------ | ------------------------------------------------------------------------------------------------ |
| 403    | The person may no longer use the app                                                             |
| 422    | With `error_code` `invalid_code`, the code is unknown, used or expired. With `errors`, malformed |
| 429    | Too many tries. Wait for `Retry-After`                                                           |

## API

Base path `/api/helper/v1`. Every request is a `POST` with a JSON body, `Accept: application/json` and `Authorization: Bearer <helper token>`. The token sees only the tasks of the person it belongs to. Send the version of the helper in `X-Helper-Version`.

| Path                    | Body                                           | Answer                                                               |
| ----------------------- | ---------------------------------------------- | -------------------------------------------------------------------- |
| `tasks/next`            | `capabilities`, `versions`, `ai`, `paused`     | `task`, or `null` when there is nothing to do, and `latest_version`  |
| `tasks/{id}/renew`      | `attempt`                                      | `lease_seconds`, `lease_expires_at`, `linkedin_enabled`              |
| `tasks/{id}/submission` | `attempt`                                      | The same. Ask right before submitting anything, and only then submit |
| `tasks/{id}/part`       | `attempt`, `part`                              | `state`, `error_code`                                                |
| `tasks/{id}/result`     | `attempt`, `result`, `provider`, `model`       | `state`, `error_code`                                                |
| `tasks/{id}/stop`       | `attempt`, `state`, `error_code`, `resumes_in` | `state`, `error_code`                                                |
| `linkedin/report`       | `event`                                        | `paused`                                                             |

- `capabilities` lists what the helper can use right now: `ai`, `browser`. `versions` lists the versions it knows of each type, such as `{"ai_check": [1]}`. It only receives tasks that fit both.
- `ai` says how each AI on the computer is, such as `{"claude": "ready", "codex": "signed_out"}`. `ready` can work now, `paused` is signed in but left alone for a while, such as after a limit, `signed_out` has no sign-in with the person's plan, and `missing` is not installed. Send `ai` in `capabilities` while at least one is `ready`. The helper only receives tasks for an AI that is `ready`. Without this field it only receives tasks for `claude`, as before there was a choice.
- `paused` is `true` while the person has the helper paused. It then receives no task, and the web app shows it as paused. It may be missing.
- `latest_version` is there only when a newer helper exists. Tell the person. Nothing else changes.
- `tasks/next` answers 426 with `error_code` `helper_outdated` and `latest_version` when the version in `X-Helper-Version` is too old to get tasks. Tell the person to update, and ask again only now and then. A task already in progress can still be finished. Without a version, a helper does not count as old.
- A task has `id`, `type`, `version`, `capability`, `ai_provider`, `attempt`, `input`, `lease_seconds`, `lease_expires_at` and `linkedin_enabled`. Send its `attempt` with every request about it. Count the lease with `lease_seconds`, because the two clocks may differ, and renew well before it ends.
- `ai_provider` is the AI the person chose for the task, `claude` or `codex`, and `null` for a task without AI. Never use another one instead, whatever goes wrong: stop the task with the code of the problem, and the person decides. The web app refuses a result that names another `provider`.
- `linkedin_enabled` says whether anything may be done on LinkedIn right now. When it is `false` or missing, open nothing there. The web app also answers 409 to `renew`, `submission`, `part` and `result` of a LinkedIn task once it is off, except the result of one that got a yes to `submission`.
- With a result of an AI task, `provider` and `model` say what answered, such as `codex` and the name of the model. Both may be missing or `null`.
- `part` is a piece of the work that stays whatever becomes of the task, for types with a `part.json`. Send it before going on, and send the same one again when there is no answer. After a 409 or 422, stop.
- `stop` gives the task up. `state` is `queued` to let it run again, `failed`, or `waiting_for_user` when the person has to do something first. `error_code` is a code such as `signed_out`, in lower case with underscores. Never send a message, which could quote personal data. The answer has the state the task really got.
- `resumes_in` goes with `ai_limit` when the AI said when its limit resets: the seconds from now until then, up to 32 days. Leave it out when that is not certain. Whatever `state` says, a task stopped with `ai_limit` returns to the queue without using up an attempt, and no task for that AI is handed out until the limit resets. Without `resumes_in` that is half an hour, and then the oldest one tries again. The person can end the wait earlier.

The codes of the helper for AI tasks, and the state it asks for:

| Code             | State              | When                                           |
| ---------------- | ------------------ | ---------------------------------------------- |
| `ai_limit`       | `queued`           | The person's plan reached its limit            |
| `ai_signed_out`  | `waiting_for_user` | The AI program is not signed in, or no longer  |
| `ai_missing`     | `waiting_for_user` | The AI program is not installed, or is too old |
| `ai_timeout`     | `failed`           | No answer in time                              |
| `invalid_result` | `failed`           | The AI gave no answer that fits the schema     |
| `ai_error`       | `queued`           | Any other problem of the AI                    |
| `helper_stopped` | `queued`           | The person stopped the helper                  |

The codes for browser tasks:

| Code                  | State              | When                                                          |
| --------------------- | ------------------ | ------------------------------------------------------------- |
| `browser_missing`     | `waiting_for_user` | Neither Edge nor Chrome is installed                          |
| `browser_closed`      | `waiting_for_user` | The person closed the window                                  |
| `browser_error`       | `queued`           | Any other problem of the browser                              |
| `address_not_allowed` | `failed`           | A page led to a site the task may not open                    |
| `page_not_recognized` | `failed`           | A page does not look as expected, so nothing was read from it |
| `not_allowed`         | `failed`           | LinkedIn is switched off. The helper opened nothing there     |
| `linkedin_<event>`    | `waiting_for_user` | LinkedIn objected. The event is one of those that pause below |

The web app itself sets `helper_lost`, `helper_removed`, `not_allowed`, `expired` and `may_have_submitted`. When it refuses a `submission` with 409 because of what would be sent, the task fails with one of these:

| Code               | When                                                                                              |
| ------------------ | ------------------------------------------------------------------------------------------------- |
| `approval_changed` | The approved application is no longer what the task has. Also cancels a task before it gets there |
| `form_changed`     | The form is not the one the person confirmed                                                      |
| `limit_reached`    | The daily limit was reached, or LinkedIn is paused                                                |
| `never_submits`    | The type never submits, as `fill_form`                                                            |

| Status | Meaning                                                                                                      |
| ------ | ------------------------------------------------------------------------------------------------------------ |
| 401    | Not linked, or no longer. Delete the browser profiles and other files, then the token                        |
| 403    | The person may no longer use the app                                                                         |
| 404    | No such task for this person                                                                                 |
| 409    | The helper does not hold the task: it was cancelled, expired or finished. Stop working on it, submit nothing |
| 422    | With `state`, the result or part was invalid and the task failed. With `errors`, the request was malformed   |
| 426    | From `tasks/next` only: the helper is too old and gets no tasks                                              |
| 429    | Too many requests. Wait for `Retry-After`                                                                    |
| 5xx    | Nothing changed. Send the same request again                                                                 |

Sending the same result again is safe: it answers 200 and counts once.

## LinkedIn

The web app hands out one LinkedIn task at a time to each person, with a pause after each, within the daily limits, and only to the computer that has the session. The others stay in the queue, so `task` may be `null` while some wait.

`linkedin/report` tells it what happened on LinkedIn, whatever became of the task. Send it before stopping the task, and take no LinkedIn task until it is accepted. Sending it again is safe. It answers 404 while LinkedIn is switched off: keep it and send it later.

| Event             | Effect                                                             |
| ----------------- | ------------------------------------------------------------------ |
| `captcha`         | Pauses all LinkedIn work until the person resumes it               |
| `security_check`  | The same                                                           |
| `warning`         | The same. Also when LinkedIn refuses to answer                     |
| `sign_in_page`    | The same. A page that needs no session asked for one               |
| `unconfirmed`     | The same. It did not say whether an application was sent           |
| `signed_out`      | The same, and this computer no longer has a session                |
| `session_removed` | This computer no longer has a session. The person removed it there |

Never send anything else about the account, such as an address, a name or text from a page.

## States

| From               | To                 | When                                                                                                           |
| ------------------ | ------------------ | -------------------------------------------------------------------------------------------------------------- |
| `queued`           | `running`          | A helper takes it                                                                                              |
| `queued`           | `cancelled`        | The person cancels, its type is switched off, or it waited until its data was deleted                          |
| `running`          | `succeeded`        | A valid result arrives in time                                                                                 |
| `running`          | `failed`           | The result or a part is invalid, the helper gives up, it may not submit, or it was the last attempt            |
| `running`          | `queued`           | The lease ends or the helper gives it back, with attempts left and nothing submitted                           |
| `running`          | `waiting_for_user` | The helper needs the person, or it stopped or its type was switched off when something may have been submitted |
| `running`          | `cancelled`        | The person cancels, or its type is switched off                                                                |
| `waiting_for_user` | `queued`           | The person retries                                                                                             |
| `waiting_for_user` | `cancelled`        | The person cancels                                                                                             |
| `failed`           | `queued`           | The person retries                                                                                             |

`succeeded` and `cancelled` are final. After a yes to `submission`, a task never returns to the queue unless the person says so.
The person can give a `queued`, `waiting_for_user` or `failed` task to another AI. The last two return to the queue with it.
