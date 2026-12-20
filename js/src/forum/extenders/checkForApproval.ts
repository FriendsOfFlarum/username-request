import app from 'flarum/forum/app';
import ResultsModal from '../components/ResultsModal';

export default function checkForApproval() {
  return new Promise(() => {
    setTimeout(() => {
      const user = app.session.user;

      // Never replace a modal the user has opened meanwhile; the result shows again on the next page load.
      if (!user || app.modal.isModalOpen()) return;

      const approvedNickname = user.lastNicknameRequest() && user.lastNicknameRequest()?.status() !== 'Sent';
      const approvedUsername = user.lastUsernameRequest() && user.lastUsernameRequest()?.status() !== 'Sent';

      if (approvedNickname || approvedUsername) {
        app.modal.show(ResultsModal, { nickname: approvedNickname });
      }
    }, 1000);
  });
}
