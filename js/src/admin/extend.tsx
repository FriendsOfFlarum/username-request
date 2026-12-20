import Extend from 'flarum/common/extenders';
import app from 'flarum/admin/app';
import UsernameRequest from '../common/models/UsernameRequest';

export default [
  // The forum payload includes the session user's requests, and the admin frontend boots from it too.
  new Extend.Store() //
    .add('username-requests', UsernameRequest),

  new Extend.Admin() //
    .permission(
      () => ({
        icon: 'fa fa-user-edit',
        label: app.translator.trans('fof-username-request.admin.permissions.moderate_requests'),
        permission: 'user.viewUsernameRequests',
      }),
      'moderate'
    )
    .permission(
      () => ({
        icon: 'fas fa-history',
        label: app.translator.trans('fof-username-request.admin.permissions.view_history'),
        permission: 'user.viewUsernameHistory',
        allowGuest: true,
      }),
      'view'
    )
    .permission(
      () => ({
        icon: 'fas fa-history',
        label: app.translator.trans('fof-username-request.admin.permissions.clear_history'),
        permission: 'user.clearUsernameHistory',
      }),
      'moderate'
    )
    .permission(
      () => ({
        icon: 'fa fa-user-edit',
        label: app.translator.trans('fof-username-request.admin.permissions.request_username'),
        permission: 'user.requestUsername',
      }),
      'start'
    )
    .permission(
      () => ({
        icon: 'fa fa-user-edit',
        label: app.translator.trans('fof-username-request.admin.permissions.request_nickname'),
        permission: 'user.requestNickname',
      }),
      'start'
    )
    .setting(
      () =>
        function () {
          return [
            <h3>Important</h3>,
            <p>
              In order for permissions to be honored correctly when using <code>flarum/nicknames</code>, be sure to set <code>Edit Own Nickname</code>{' '}
              to <code>admin</code> in that extension, and use the permissions provided by this extension instead.
            </p>,
          ];
        }
    ),
];
