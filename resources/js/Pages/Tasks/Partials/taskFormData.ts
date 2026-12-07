import type { TaskDetail } from '@/types/tasks';
import type { TaskFormData } from './TaskFields';

const text = (value: string | number | null | undefined): string =>
    value === null || value === undefined ? '' : String(value);
const ids = (values: number[]): string[] => values.map(String);
/** "07:40:33" -> "07:40": a time input with seconds shows them and clips AM/PM. */
const clock = (value: string | null | undefined): string => text(value).slice(0, 5);

/** The day after a "YYYY-MM-DD" date, in the same form. Worked in UTC so no time zone can shift the day. */
function nextDay(date: string): string {
    const [year, month, day] = date.split('-').map(Number);
    if (!year || !month || !day) return date;

    return new Date(Date.UTC(year, month - 1, day + 1)).toISOString().slice(0, 10);
}

/**
 * A new task starts today at 9am, like the old form, and falls due
 * tomorrow at 5pm. It used to fall due at the start, so it was overdue
 * the moment it was saved.
 */
export function blankTaskFormData(today: string): TaskFormData {
    return {
        subscriber: '',
        sub_subscriber: [],
        owner: [],
        viewer: [],
        alertind: '',
        title: '',
        task_start_date: today,
        task_start_time: '09:00',
        task_due_date: nextDay(today),
        task_due_time: '17:00',
        task_appointment_date: '',
        task_appointment_time: '',
        invoice_no: '',
        sales: '',
        remark: '',
    };
}

/** An existing task's current values. */
export function taskFormData(task: TaskDetail): TaskFormData {
    // A task saved before the assignee was kept off Owners and Helping drops
    // them here, so saving it doesn't trip that rule over a hidden choice.
    const subscriber = text(task.people.subscriber);
    const notAssignee = (values: number[]) => ids(values).filter((id) => id !== subscriber);

    return {
        subscriber,
        sub_subscriber: notAssignee(task.people.sub_subscribers),
        owner: notAssignee(task.people.owners),
        viewer: ids(task.people.viewers),
        alertind: text(task.alert),
        title: task.title,
        task_start_date: text(task.start_date),
        task_start_time: clock(task.start_time),
        task_due_date: text(task.due_date),
        task_due_time: clock(task.due_time),
        task_appointment_date: text(task.appointment_date),
        task_appointment_time: clock(task.appointment_time),
        invoice_no: text(task.invoice_no),
        sales: text(task.sales),
        remark: text(task.remark),
    };
}
