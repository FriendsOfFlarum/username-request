export default class RequestsListState {
    constructor(app: any);
    app: any;
    /**
     * Whether or not the flags are loading.
     *
     * @type {Boolean}
     */
    loading: boolean;
    generation: number;
    cache: any[];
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
