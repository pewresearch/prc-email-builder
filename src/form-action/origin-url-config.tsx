/**
 * WordPress Dependencies
 */
import { __ } from '@wordpress/i18n';
import { Notice, TextControl } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { store as blockEditorStore } from '@wordpress/block-editor';

/**
 * Internal Dependencies
 */
import useConfirmLinkCheck from './use-confirm-link-check';

type OriginUrlConfigProps = {
	config: Record<string, string>;
	setConfig: (key: string, value: string) => void;
	clientId?: string;
};

/**
 * Names of the form fields the signup warning reads. They match the trusted
 * field names in Form_Send_System_Email.
 */
const SIGNUP_FIELD = 'mailchimp_signup';
const EMAIL_KEY_FIELD = 'system_email_key';
const EMAIL_ID_FIELD = 'newsletter_post_id';

type FormFacts = {
	hasSignupBox: boolean;
	systemEmailKey: string;
	postId: number;
};

/**
 * Config UI for the Send System Email form action.
 *
 * @param props
 * @param props.config    Current action config values.
 * @param props.setConfig Updates a single config key.
 * @param props.clientId  The form block's client ID.
 */
export default function OriginUrlConfigComponent({
	config,
	setConfig,
	clientId,
}: OriginUrlConfigProps) {
	const originUrl = config?.originUrl ?? '';

	const facts = useSelect(
		(select): FormFacts => {
			const empty = {
				hasSignupBox: false,
				systemEmailKey: '',
				postId: 0,
			};
			if (!clientId) {
				return empty;
			}
			const store = select(blockEditorStore) as unknown as {
				getClientIdsOfDescendants: (ids: string[]) => string[];
				getBlockAttributes: (id: string) => {
					value?: string;
					metadata?: { name?: string };
				} | null;
			};
			const found = { ...empty };
			store.getClientIdsOfDescendants([clientId]).forEach((id) => {
				const attributes = store.getBlockAttributes(id);
				const name = attributes?.metadata?.name;
				const value = String(attributes?.value ?? '').trim();
				if (SIGNUP_FIELD === name) {
					found.hasSignupBox = true;
				} else if (
					EMAIL_KEY_FIELD === name &&
					'' === found.systemEmailKey
				) {
					found.systemEmailKey = value;
				} else if (EMAIL_ID_FIELD === name && 0 === found.postId) {
					found.postId = parseInt(value, 10) || 0;
				}
			});
			return found;
		},
		[clientId]
	);

	const missingConfirmLink = useConfirmLinkCheck(
		facts.hasSignupBox,
		facts.systemEmailKey,
		facts.postId
	);

	return (
		<>
			<TextControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={__('Origin URL', 'prc-email-builder')}
				help={__(
					'Optional URL recorded as the submission origin for Mailchimp merge fields. Falls back to the page referer when empty.',
					'prc-email-builder'
				)}
				value={originUrl}
				onChange={(value) => setConfig('originUrl', value)}
			/>
			{missingConfirmLink && (
				<Notice status="warning" isDismissible={false}>
					{__(
						'This form has a newsletter signup box, but the email it sends has no "Confirm signup link" bit. Readers will get a separate confirmation email after this one. Add the bit to the email to put the link in it.',
						'prc-email-builder'
					)}
				</Notice>
			)}
		</>
	);
}
