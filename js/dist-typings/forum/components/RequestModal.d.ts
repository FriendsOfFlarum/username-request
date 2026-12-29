export default class RequestModal extends FormModal<import("flarum/common/components/FormModal").IFormModalAttrs, undefined> {
    constructor();
    oninit(vnode: any): void;
    username: any;
    userRequestAttr: string | undefined;
    lastRequest: any;
    success: boolean | undefined;
    password: any;
    translationPrefix: string | undefined;
    title(): string | any[];
    content(): JSX.Element;
    deleteRequest(e: any): void;
    deleteLoading: boolean | undefined;
    successAlert: number | undefined;
    /**
     * The member's current request, if it isn't the one this modal has.
     */
    fetchReplacement(): Promise<any>;
    onsubmit(e: any): void;
    submitLoading: boolean | undefined;
    onerror(error: any): void;
}
import FormModal from 'flarum/common/components/FormModal';
