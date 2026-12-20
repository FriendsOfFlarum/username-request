import app from 'flarum/forum/app';
import { extend } from 'flarum/common/extend';
import Button from 'flarum/common/components/Button';
import RequestModal from '../components/RequestModal';

import type Mithril from 'mithril';
import type ItemList from 'flarum/common/utils/ItemList';
import type SettingsPage from 'flarum/forum/components/SettingsPage';

export default function addRequestSetting() {
  extend('flarum/forum/components/SettingsPage', 'accountItems', function (items: ItemList<Mithril.Children>) {
    const canRequestUsername = app.forum.attribute<boolean>('canRequestUsername');

    if (!canRequestUsername) return;

    items.add(
      'username-request',
      <Button className="Button" onclick={() => app.modal.show(RequestModal)}>
        {app.translator.trans('fof-username-request.forum.settings.username_request_button')}
      </Button>
    );
  });

  extend('flarum/forum/components/SettingsPage', 'accountItems', function (this: SettingsPage, items: ItemList<Mithril.Children>) {
    if (!('flarum-nicknames' in flarum.extensions)) return;

    if (app.forum.attribute<string>('displayNameDriver') !== 'nickname') return;

    if (!app.forum.attribute<boolean>('canRequestNickname')) return;

    // flarum/nicknames already shows its own "Change Nickname" button to users who may edit their nickname directly.
    if (this.user?.attribute<boolean>('canEditNickname')) return;

    items.add(
      'nickname-request',
      <Button className="Button" onclick={() => app.modal.show(RequestModal, { nickname: true })}>
        {app.translator.trans('fof-username-request.forum.settings.nickname_request_button')}
      </Button>
    );
  });
}
