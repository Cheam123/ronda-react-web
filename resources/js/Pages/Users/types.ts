/** A user as App\Http\Resources\Users\UserResource sends it. */
export interface User {
    id: number;
    name: string;
    username: string | null;
    email: string;
    mobile: string;
    gender: 'M' | 'F' | null;
    gender_label: string | null;
    type: number;
    type_label: string;
    status: number;
    enable_notification: number;
}
