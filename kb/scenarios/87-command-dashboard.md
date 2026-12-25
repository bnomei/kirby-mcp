# Scenario: Show the Kirby command dashboard or track background task progress

Use `kirby_command_tasks` for status, elapsed time and cancellation. In a compatible MCP Apps host the tool result opens the dashboard. The host loads `ui://kirby/command-tasks` itself. A resource link alone does not open the app.

## “Let me run a command”

Call `kirby_command_tasks` with `{}`. This lists recent tasks without starting anything. In hosts that allow app tool calls, the user can type a command, accept a suggestion with Tab and press Enter. If they later ask what happened, list again. You can see tasks for the same project, host and identity, not their unsubmitted input or arguments.

## “Run this and show me progress”

Check `kirby://commands` and `kirby://cli/command/{command}` when unsure of the command or its arguments. Use only permitted Kirby commands. For example, to start a requested duplicate UUID check once:

```json
{ "action": "start", "command": "uuid:duplicates" }
```

The same call opens the dashboard. Pass arguments as separate strings in `arguments`. Use non-interactive commands only. Tasks cannot answer prompts such as `uuid:duplicates --fix` or `make:*` overwrite confirmations. Set `allowWrite: true` only after explicit approval for that command and its arguments. If the response is lost, list before retrying. Never restart a task just to show it.

## “Is it done?”

In hosts that allow app tool calls, the visible dashboard lists tasks every 5 seconds when idle and every 1.5 seconds while work is active, waiting for each response before scheduling the next poll. It pauses polling while hidden and refreshes immediately on return (after any pending request settles). Hosts without app tool calls show a snapshot. Automatic refreshes preserve typed input, write confirmation and error messages; they never retry starts or cancellations. To follow a task yourself, use `action: "get"` with its `taskId` at `pollIntervalMs` while `status` is `working`. Without an app, report the status in chat. To stop a requested task, call `action: "cancel"` with its ID and wait for the final status. Cancellation cannot undo changes.

Check `result.isError` even when `status` is `completed`. For `uuid:duplicates`, exit code 0 means the check found no duplicates. A nonzero exit alone cannot tell you which IDs are duplicated or whether the check failed for another reason. If the user needs a report, choose `kirby_run_cli_command` from the start. The dashboard cannot attach to an existing foreground command or recover its output.
