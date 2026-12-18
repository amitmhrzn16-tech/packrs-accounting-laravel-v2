/**
 * Who did a thing, and through what.
 *
 * `via` is null for every row written by a person at the screen, which is
 * every row before connectors existed. When it is set, the action was taken
 * through a Claude connector acting as that person — correctly, because a
 * connector carries their access and not one permission more, which is also
 * exactly why the log has to say so. "Did I approve this, or did something
 * approve it as me?" should not be a question anybody has to guess at.
 *
 * One function, because two screens show this and wording it twice is how
 * they come to disagree.
 */

export interface EntryLogActor {
  performed_by_name?: string | null;
  performed_by_type?: string | null;
  via?: string | null;
  via_name?: string | null;
}

export function actorLabel(log: EntryLogActor, fallback = 'System'): string {
  const who = log.performed_by_name || fallback;
  const staff = log.performed_by_type === 'staff' ? ' (staff)' : '';

  if (!log.via) return `${who}${staff}`;

  const channel = log.via === 'mcp' ? 'Claude connector' : log.via;

  return log.via_name
    ? `${who}${staff} via ${channel} "${log.via_name}"`
    : `${who}${staff} via ${channel}`;
}
