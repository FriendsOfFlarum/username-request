import app from 'flarum/forum/app';

export default class RequestsListState {
  constructor(app) {
    this.app = app;

    /**
     * Whether or not the flags are loading.
     *
     * @type {Boolean}
     */
    this.loading = false;

    this.generation = 0;

    this.cache = [];
  }

  /**
   * Load the pending requests into app.cache.username_requests, unless they are
   * loaded or loading already.
   */
  load() {
    if (this.loading || app.cache.username_requests) return;

    // The cache stays unset, so a later load() (e.g. the requests page) retries.
    this.fetch().catch(() => {});
  }

  /**
   * Load them again after a change. Does nothing for members who never loaded
   * them: only moderators may.
   *
   * @return {Promise<void>} Rejects when the list couldn't be loaded; the old one is kept.
   */
  refresh() {
    if (!this.loading && !app.cache.username_requests) return Promise.resolve();

    return this.fetch();
  }

  fetch() {
    // A response to an earlier request may be out of date by the time it arrives.
    const generation = ++this.generation;

    this.loading = true;
    m.redraw();

    return app.store
      .find('username-requests')
      .then((requests) => {
        if (generation !== this.generation) return;

        delete requests.payload;
        app.cache.username_requests = requests.sort((a, b) => a.createdAt() - b.createdAt());
      })
      .finally(() => {
        if (generation !== this.generation) return;

        this.loading = false;
        m.redraw();
      });
  }
}
