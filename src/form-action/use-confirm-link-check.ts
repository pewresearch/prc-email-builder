/**
 * WordPress Dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { useEffect, useState } from '@wordpress/element';

type ConfirmLinkCheck = {
	confirmation: boolean;
	requires_click: boolean;
	found: boolean;
	has_confirm_link: boolean;
};

const CHECK_PATH = '/prc-email-builder/v1/system-email-confirm-link';

/**
 * Whether the system email a form sends needs the confirm-link warning.
 *
 * The warning shows only when a newsletter signup waits for a click (single
 * opt-in is off), the form has the signup box, and the email the form names
 * has no confirm-link bit. A form that picks its email at send time names
 * none, so it gets no warning.
 *
 * @param hasSignupBox   Whether the form has the newsletter signup box.
 * @param systemEmailKey Authored `system_email_key` value, or ''.
 * @param postId         Authored `newsletter_post_id` value, or 0.
 */
export default function useConfirmLinkCheck(
	hasSignupBox: boolean,
	systemEmailKey: string,
	postId: number
): boolean {
	const [missing, setMissing] = useState(false);

	useEffect(() => {
		if (!hasSignupBox || ('' === systemEmailKey && 0 === postId)) {
			setMissing(false);
			return undefined;
		}
		let cancelled = false;
		const args: Record<string, string | number> =
			postId > 0
				? { post_id: postId }
				: { system_email_key: systemEmailKey };
		apiFetch<ConfirmLinkCheck>({ path: addQueryArgs(CHECK_PATH, args) })
			.then((check) => {
				if (!cancelled) {
					setMissing(
						check.requires_click &&
							check.found &&
							!check.has_confirm_link
					);
				}
			})
			.catch(() => {
				if (!cancelled) {
					setMissing(false);
				}
			});
		return () => {
			cancelled = true;
		};
	}, [hasSignupBox, systemEmailKey, postId]);

	return missing;
}
