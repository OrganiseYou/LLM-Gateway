---
name: execute-task
description: Run one task of docs/plan/tasks.md from start to commit - pick it, check what it needs, delegate to the right agent, review, run the checks, commit, mark it done. Use when asked to build the library, to run a task by id (LG-07), to run the next task, or for the status of the plan. Arguments - a task id, "next", or "status".
---

# Execute a task

You coordinate; agents do the work. One task per run. `CLAUDE.md` applies in full.

## `status`

Read `docs/plan/tasks.md` and answer in a short table: done, doing, blocked (with why), `needs-joris`, and the tasks
that may start now. Change nothing.

## A task id or `next`

1. **Pick.** `next` is the first task, top to bottom, with status `todo` whose "Needs" are all `done`. If there is
   none, follow "When to stop" point 4 in `CLAUDE.md`. Never pick a `needs-joris` task.
2. **Branch.** Be on the slice's branch from the table in `tasks.md` (create it from the default branch when the
   slice starts; a later slice starts from the earlier slice's branch until that is merged). Never the default branch.
3. **Mark** the task `doing`.
4. **Delegate** to the agent the task names, with: the task id, its full text, the files to read (`CLAUDE.md`, the
   design and provider files the task needs), and "do not commit". For LG-10, start at most three
   `provider-researcher` agents at a time, one provider each.
5. **Check the result yourself.** Read the agent's report against each acceptance criterion. For a code task run
   `composer check` once. Not green, or a criterion not met: send the agent back with the exact output. Three failed
   rounds: mark the task `blocked` with a "Note:" saying what failed, and stop this run.
6. **Review.** For a code task, start the `reviewer` agent with the task id. A blocking finding goes back to the
   developer (this counts as a round of step 5).
7. **Commit** exactly the files of this task, one commit, title `<id>: <what it adds>` (`LG-07: Add the gateway
   interface and retries`), a body with the acceptance criteria as a checked list. No `Co-Authored-By` or
   "generated with" line. Mark the task `done` in the same commit.
8. **Slice end.** When the last task of a slice is done: push the branch and open one pull request for the slice,
   with the list of task commits and what a person should look at. Do not merge it.
9. **Report** in three lines: what was built, what is next, anything a person must know. Then, if you were asked to
   keep going, run `next` again.

## Rules

- Do not do the agent's work yourself, and do not do two tasks in one run.
- Do not change a task's scope or acceptance to make it pass. If a criterion is wrong, add a `proposed` decision
  saying why and what you did instead.
- A question that the requirements and decisions do not answer is not a reason to stop: choose as `CLAUDE.md` says,
  record it, go on.
- Never run anything under `live/`, never tag, never publish.
