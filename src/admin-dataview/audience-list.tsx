import apiFetch from '@wordpress/api-fetch';
import { dispatch } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { edit, external, trash } from '@wordpress/icons';
import { store as noticesStore } from '@wordpress/notices';

import {
	DeleteAudienceModal,
	EditAudienceModal,
	EditNewsletterListModal,
	type ActionModalProps,
} from './audience-action-modals';
import {
	isNewsletterList,
	isStoredAudience,
	type AudienceListRow,
} from './audience-catalog';
import { getAudienceErrorMessage } from './audience-builder-views';
import { createCampaignForList } from '../library/create-campaign-draft';
import { getEmailConfig } from '../library/types';

export const AUDIENCE_DEFAULT_VISIBLE_FIELDS = [
	'recordType',
	'status',
	'count',
	'builder',
	'sentCount',
	'avgOpenRate',
	'avgClickRate',
	'lastSentAt',
];

async function createTransactionalFromAudience(item: AudienceListRow) {
	try {
		const result = await apiFetch<{ edit_url?: string }>({
			path: '/prc-email-builder/v1/transactional/create-from-audience',
			method: 'POST',
			data: { audience_key: item.id },
		});
		if (result?.edit_url) {
			window.location.assign(result.edit_url);
			return;
		}
		dispatch(noticesStore).createErrorNotice(
			__(
				'Draft created but no editor URL was returned.',
				'prc-email-builder'
			),
			{ type: 'snackbar' }
		);
	} catch (reason) {
		dispatch(noticesStore).createErrorNotice(
			getAudienceErrorMessage(reason),
			{
				type: 'snackbar',
			}
		);
	}
}

export async function createCampaignFromList(
	termId: number,
	campaignPattern: string
) {
	try {
		window.location.assign(
			await createCampaignForList(termId, campaignPattern)
		);
	} catch (reason) {
		dispatch(noticesStore).createErrorNotice(
			getAudienceErrorMessage(reason),
			{ type: 'snackbar' }
		);
	}
}

export function getAudienceActions(onRefresh?: () => void) {
	return [
		{
			id: 'create-campaign',
			label: __('Create campaign', 'prc-email-builder'),
			isPrimary: false,
			isEligible: (item: AudienceListRow) => isNewsletterList(item),
			callback: ([item]: AudienceListRow[]) => {
				if (isNewsletterList(item)) {
					void createCampaignFromList(
						item.termId,
						item.campaignPattern
					);
				}
			},
		},
		{
			id: 'view-newsletter-list',
			label: __('View', 'prc-email-builder'),
			icon: external,
			isEligible: (item: AudienceListRow) =>
				isNewsletterList(item) && !!item.viewUrl,
			callback: ([item]: AudienceListRow[]) => {
				if (isNewsletterList(item) && item.viewUrl) {
					window.open(item.viewUrl, '_blank', 'noopener');
				}
			},
		},
		{
			id: 'edit-newsletter-list',
			label: __('Edit', 'prc-email-builder'),
			icon: edit,
			modalHeader: __('Edit newsletter list', 'prc-email-builder'),
			modalSize: 'medium' as const,
			isEligible: (item: AudienceListRow) =>
				isNewsletterList(item) &&
				getEmailConfig()?.canManageLists === true,
			RenderModal: (props: ActionModalProps) => (
				<EditNewsletterListModal {...props} onRefresh={onRefresh} />
			),
		},
		{
			id: 'create-transactional-email',
			label: __('Create transactional email', 'prc-email-builder'),
			isPrimary: false,
			isEligible: (item: AudienceListRow) => isStoredAudience(item),
			callback: ([item]: AudienceListRow[]) =>
				createTransactionalFromAudience(item),
		},
		{
			id: 'edit-audience',
			label: __('Edit', 'prc-email-builder'),
			icon: edit,
			modalHeader: __('Edit audience', 'prc-email-builder'),
			isEligible: (item: AudienceListRow) => isStoredAudience(item),
			RenderModal: (props: ActionModalProps) => (
				<EditAudienceModal {...props} onRefresh={onRefresh} />
			),
		},
		{
			id: 'delete-audience',
			label: __('Delete permanently', 'prc-email-builder'),
			icon: trash,
			modalHeader: __('Delete audience', 'prc-email-builder'),
			isDestructive: true,
			isEligible: (item: AudienceListRow) => isStoredAudience(item),
			RenderModal: (props: ActionModalProps) => (
				<DeleteAudienceModal {...props} onRefresh={onRefresh} />
			),
		},
	];
}
