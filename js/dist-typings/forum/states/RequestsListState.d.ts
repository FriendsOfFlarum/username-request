export default class RequestsListState {
    constructor(app: any);
    app: any;
    /**
     * Whether the pending requests are being loaded.
     *
     * @type {Boolean}
     */
    loading: boolean;
    generation: number;
    /**
     * Load the pending requests into app.cache.username_requests, unless they are
     * loaded or loading already.
     */
    load(): void;
    /**
     * Load them again after a change. Does nothing for members who never loaded
     * them: only moderators may.
     *
     * @return {Promise<void>} Rejects when the list couldn't be loaded; the old one is kept.
     */
    refresh(): Promise<void>;
    fetch(): Promise<void>;
}
