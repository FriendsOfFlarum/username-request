import 'flarum/forum/ForumApplication';
import 'flarum/common/models/User';

import RequestsListState from '../forum/states/RequestsListState';
import type UsernameRequest from '../common/models/UsernameRequest';

declare module 'flarum/forum/ForumApplication' {
  export default interface ForumApplication {
    usernameRequests: RequestsListState;
  }
}

declare module 'flarum/common/models/User' {
  export default interface User {
    lastNicknameRequest(): UsernameRequest | null;
    lastUsernameRequest(): UsernameRequest | null;
    // Each entry maps an old username to when it was replaced (Unix time); absent when the actor may not view it.
    usernameHistory(): Record<string, number>[] | null | undefined;
    // Only sent when the user is fetched on their own.
    canClearUsernameHistory(): boolean | undefined;
  }
}
