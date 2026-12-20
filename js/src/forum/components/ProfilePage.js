import app from 'flarum/forum/app';
import UserPage from 'flarum/forum/components/UserPage';
import Button from 'flarum/common/components/Button';
import humanTime from 'flarum/common/helpers/humanTime';
import extractText from 'flarum/common/utils/extractText';

export default class ProfileConfigurePane extends UserPage {
  oninit(vnode) {
    super.oninit(vnode);
    this.loading = true;

    this.loadUser(m.route.param('username'));
  }

  content() {
    const history = this.user.usernameHistory() || [];

    return (
      <div className="UsernameHistory">
        {this.user.canClearUsernameHistory() && (history.length || this.clearing) ? (
          <div className="UsernameHistory-controls">
            <Button className="Button" icon="fas fa-eraser" loading={this.clearing} onclick={this.clearHistory.bind(this)}>
              {app.translator.trans('fof-username-request.forum.user.clear_history_button')}
            </Button>
          </div>
        ) : null}
        <table className="NotificationGrid">
          {history
            .slice(0)
            .reverse()
            .map((username) => {
              var oldUsername = Object.keys(username)[0];
              return (
                <tr>
                  <td>{oldUsername}</td>
                  <td>{humanTime(this.calculateTime(username[oldUsername]))}</td>
                </tr>
              );
            })}
        </table>
      </div>
    );
  }

  clearHistory() {
    const message = app.translator.trans('fof-username-request.forum.user.clear_history_confirmation', { username: this.user.username() });

    if (!confirm(extractText(message))) return;

    const route = m.route.get();
    this.clearing = true;

    this.user
      .save({ usernameHistory: null })
      .then(
        () => {
          // Don't pull the moderator back if they moved on while the request was running.
          if (m.route.get() === route) m.route.set(app.route.user(this.user));
        },
        () => {}
      )
      .finally(() => {
        this.clearing = false;
        m.redraw();
      });
  }

  show(user) {
    this.user = user;

    m.redraw();
  }

  calculateTime(time) {
    var d = new Date(0);
    return d.setUTCSeconds(time);
  }
}
