import Form from 'flarum/common/components/Form';
import app from 'flarum/forum/app';
import Stream from 'flarum/common/utils/Stream';
import FormModal from 'flarum/common/components/FormModal';
import Button from 'flarum/common/components/Button';

export default class RequestModal extends FormModal {
  oninit(vnode) {
    super.oninit(vnode);

    this.username = Stream(this.attrs.nickname ? app.session.user.displayName() : app.session.user.username());

    this.userRequestAttr = `last${this.attrs.nickname ? 'Nickname' : 'Username'}Request`;

    this.lastRequest = app.session.user[this.userRequestAttr]();

    if (this.lastRequest) this.username(this.lastRequest.requestedUsername());

    this.success = false;

    this.password = Stream('');

    this.translationPrefix = `fof-username-request.forum.${this.attrs.nickname ? 'nickname' : 'username'}_modals.request`;
  }

  className() {
    return 'RequestUsernameModal Modal--small';
  }

  title() {
    return app.translator.trans(`${this.translationPrefix}.title`);
  }

  content() {
    if (this.success) {
      return (
        <div className="Modal-body">
          <Form className="Form--centered">
            <p className="helpText">{app.translator.trans(`${this.translationPrefix}.confirmation_message`)}</p>
            <div className="Form-group">
              <Button className="Button Button--primary Button--block" onclick={this.hide.bind(this)}>
                {app.translator.trans(`${this.translationPrefix}.dismiss_button`)}
              </Button>
            </div>
          </Form>
        </div>
      );
    }

    return (
      <div className="Modal-body">
        <Form className="Form--centered">
          {this.lastRequest ? (
            <p className="helpText">
              {app.translator.trans(`${this.translationPrefix}.current_request`, {
                name: this.lastRequest.requestedUsername(),
              })}
            </p>
          ) : (
            ''
          )}
          <div className="Form-group">
            <input
              type="text"
              name="text"
              className="FormControl"
              placeholder={app.session.user.username()}
              bidi={this.username}
              disabled={this.deleteLoading || this.submitLoading}
            />
          </div>
          {app.forum.attribute('passwordlessSignUp') ? null : (
            <div className="Form-group">
              <input
                type="password"
                name="password"
                className="FormControl"
                placeholder={app.translator.trans('core.forum.change_email.confirm_password_placeholder')}
                bidi={this.password}
                disabled={this.deleteLoading || this.submitLoading}
              />
            </div>
          )}
          <div className="Form-group">
            {Button.component(
              {
                className: 'Button Button--primary Button--block',
                type: 'submit',
                loading: this.submitLoading,
                disabled: this.deleteLoading,
              },
              app.translator.trans(`${this.translationPrefix}.submit_button`)
            )}
          </div>
          {this.lastRequest ? (
            <div className="Form-group">
              {Button.component(
                {
                  className: 'Button Button--primary Button--block',
                  onclick: this.deleteRequest.bind(this),
                  loading: this.deleteLoading,
                  disabled: this.submitLoading,
                },
                app.translator.trans(`${this.translationPrefix}.delete_button`)
              )}
            </div>
          ) : (
            ''
          )}
        </Form>
      </div>
    );
  }

  deleteRequest(e) {
    e.preventDefault();

    if (this.deleteLoading || this.submitLoading) return;

    this.deleteLoading = true;

    this.lastRequest
      .delete()
      .catch((error) => {
        if (error.status !== 404) throw error;

        // It was deleted or replaced in another tab.
        return this.fetchReplacement();
      })
      .then((replacement) => {
        this.lastRequest = replacement;
        app.session.user[this.userRequestAttr] = Stream(replacement);

        if (replacement) {
          this.username(replacement.requestedUsername());
          return;
        }

        this.successAlert = app.alerts.show({ type: 'success' }, app.translator.trans(`${this.translationPrefix}.deleted`));
        app.usernameRequests.refresh().catch(() => {});
        this.hide();
      })
      .catch(() => {})
      .then(() => {
        this.deleteLoading = false;
        m.redraw();
      });
  }

  /**
   * The member's current request, if it isn't the one this modal has.
   */
  fetchReplacement() {
    const user = app.session.user;

    return app.store.find('users', user.id(), { include: this.userRequestAttr }).then(() => {
      // Uncovers the model's own relationship, which a request made on this page hides.
      delete user[this.userRequestAttr];

      const current = user[this.userRequestAttr]();

      return current && current.id() !== this.lastRequest.id() ? current : undefined;
    });
  }

  onsubmit(e) {
    e.preventDefault();

    if (this.deleteLoading || this.submitLoading) return;

    this.alertAttrs = null;

    const currentAttr = this.attrs.nickname ? app.session.user.displayName() : app.session.user.username();
    if (this.username() === currentAttr) {
      this.alertAttrs = { type: 'error', content: app.translator.trans(`${this.translationPrefix}.unchanged_message`) };
      return;
    }

    this.submitLoading = true;

    app.store
      .createRecord('username-requests')
      .save(
        {
          requestedUsername: this.username(),
          forNickname: this.attrs.nickname,
        },
        {
          meta: { password: this.password() },
          errorHandler: this.onerror.bind(this),
        }
      )
      .then((request) => {
        app.session.user[this.userRequestAttr] = Stream(request);
        app.usernameRequests.refresh().catch(() => {});
        this.success = true;
        this.alertAttrs = null;
      })
      .catch(() => {})
      .then(this.loaded.bind(this));
  }

  onerror(error) {
    this.submitLoading = false;

    if (error.status === 401) {
      error.alert.content = app.translator.trans('core.forum.change_email.incorrect_password_message');
    }

    super.onerror(error);
  }
}
