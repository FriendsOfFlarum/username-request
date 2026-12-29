import app from 'flarum/forum/app';
import Button from 'flarum/common/components/Button';
import Modal from 'flarum/common/components/Modal';
import username from 'flarum/common/helpers/username';
import Stream from 'flarum/common/utils/Stream';
import withAttr from 'flarum/common/utils/withAttr';

export default class ActionModal extends Modal {
  oninit(vnode) {
    super.oninit(vnode);

    this.request = this.attrs.request;

    this.approved = Stream('Rejected');

    this.reason = Stream('');

    this.translationPrefix = `fof-username-request.forum.${this.request.forNickname() ? 'nickname' : 'username'}_modals.action`;
  }

  title() {
    return app.translator.trans(`${this.translationPrefix}.title`);
  }

  className() {
    return 'RequestActionModal Modal--medium';
  }

  content() {
    return (
      <div className="Modal-body">
        <div className="Form">
          <h3 className="Notification-content">
            {app.translator.trans(`${this.translationPrefix}.name`, {
              name: username(this.request.user()),
              requestedName: this.request.requestedUsername(),
            })}
          </h3>
          <p className="help">{app.translator.trans(`${this.translationPrefix}.help_text`)}</p>
          <legend>{app.translator.trans(`${this.translationPrefix}.decision_title`)}</legend>
          <div className="Form-group">
            <label className="checkbox">
              <input
                type="radio"
                name="approved"
                value="Approved"
                checked={this.approved() === 'Approved'}
                onclick={withAttr('value', this.approved)}
              />
              {app.translator.trans(`${this.translationPrefix}.approval_label`)}
            </label>
            <label className="checkbox">
              <input
                type="radio"
                name="rejected"
                value="Rejected"
                checked={this.approved() === 'Rejected'}
                onclick={withAttr('value', this.approved)}
              />
              {app.translator.trans(`${this.translationPrefix}.rejected_label`)}
            </label>
          </div>
          {this.approved() === 'Rejected' ? (
            <div className="Form-group">
              <legend>{app.translator.trans(`${this.translationPrefix}.reason_title`)}</legend>
              <div className="BasicsPage-reason-input">
                <textarea className="FormControl" value={this.reason()} disabled={this.loading} oninput={withAttr('value', this.reason)} />
              </div>
            </div>
          ) : (
            ''
          )}
          <div className="Form-group">
            {Button.component(
              {
                className: 'Button Button--primary Button--block',
                type: 'submit',
                loading: this.loading,
                disabled: this.approved() === 'Rejected' && !this.reason() ? true : false,
              },
              app.translator.trans(`${this.translationPrefix}.submit_button`)
            )}
          </div>
        </div>
      </div>
    );
  }

  onsubmit(e) {
    e.preventDefault();

    this.loading = true;

    this.request
      .save({
        reason: this.reason(),
        action: this.approved(),
      })
      .then(() => {
        this.successAlert = app.alerts.show({ type: 'success' }, app.translator.trans(`${this.translationPrefix}.success`));

        app.cache.username_requests = app.cache.username_requests.filter((request) => request.id() !== this.request.id());
      })
      .catch((error) => {
        if (error.status !== 404) return;

        // The request was withdrawn, replaced or decided meanwhile. Reloading the list dismisses core's own error alert.
        app.usernameRequests
          .refresh()
          .then(() => app.alerts.show({ type: 'error' }, app.translator.trans('fof-username-request.forum.pending_requests.outdated_message')))
          .catch(() => {});
      })
      .then(() => this.hide());
  }
}
