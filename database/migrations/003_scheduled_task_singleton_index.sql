CREATE UNIQUE INDEX idx_scheduled_tasks_singleton_type
ON scheduled_tasks (user_id, task_type)
WHERE user_id IS NOT NULL
  AND task_type IN ('schedule_morning_digest', 'schedule_tomorrow_digest');
