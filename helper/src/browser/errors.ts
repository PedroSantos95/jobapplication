/** Also the codes the web app has a text for. */
export type BrowserErrorCode =
    | 'browser_missing'
    | 'browser_closed'
    | 'browser_error'
    | 'address_not_allowed'
    | 'page_not_recognized'
    | 'not_allowed';

/** Never carries anything from a page. */
export class BrowserError extends Error {
    readonly code: BrowserErrorCode;

    constructor(code: BrowserErrorCode) {
        super(`The browser stopped with ${code}.`);
        this.code = code;
    }
}
