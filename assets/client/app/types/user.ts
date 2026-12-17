import { Account } from './account';

/** Shape of /api/users as serialized by the `user:read` group. */
export interface User {
    readonly id: number;
    email?: string;
    name: string;
    avatar?: string;
    avatarUrl?: string;
    accounts: Account[];
}
