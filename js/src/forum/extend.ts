import Extend from 'flarum/common/extenders';
import User from 'flarum/common/models/User';
import Forum from 'flarum/common/models/Forum';
import UsernameRequest from '../common/models/UsernameRequest';

import RequestsPage from './components/RequestsPage';
import ProfilePage from './components/ProfilePage';

export default [
  new Extend.Routes() //
    .add('username_requests', '/username-requests', RequestsPage)
    .add('username_history', '/u/:username/history', ProfilePage),

  new Extend.Store() //
    .add('username-requests', UsernameRequest),

  new Extend.Model(User) //
    .hasOne<UsernameRequest>('lastNicknameRequest')
    .hasOne<UsernameRequest>('lastUsernameRequest')
    .attribute<Record<string, number>[] | null | undefined>('usernameHistory')
    .attribute<boolean | undefined>('canClearUsernameHistory'),

  new Extend.Model(Forum) //
    .attribute<boolean>('canRequestUsername')
    .attribute<boolean>('canRequestNickname')
    .attribute<boolean>('canViewUsernameRequests')
    .attribute<boolean>('passwordlessSignUp'),
];
