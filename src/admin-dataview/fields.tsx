/**
 * Field module: JS parts of the Campaigns, Transactional, and Audiences list
 * fields that `Email_Lists` declares in PHP.
 */
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { chartBar } from '@wordpress/icons';

import {
	formatRate,
	getMailchimpTargetLabel,
	isNewsletterList,
	isStoredAudience,
	OTHER_BUILDER,
	type AudienceListRow,
	type AudienceRecordType,
} from './audience-catalog';
import SendStatusBadge from '../library/components/send-status-badge';
import type { EmailLibraryRow } from '../library/types';

type EmailArgs = { item: EmailLibraryRow };
type AudienceArgs = { item: AudienceListRow };

function rowStatsAvailable(item: EmailLibraryRow): boolean {
	if (typeof item.stats_available === 'boolean') {
		return item.stats_available;
	}
	if (item.type === 'campaign') {
		return item.mailchimp_status === 'sent';
	}
	return (
		item.mandrill_status === 'sent' ||
		item.mandrill_status === 'partial' ||
		item.mandrill_status === 'active'
	);
}

function formatEngagementRate(rate: number | null | undefined): string {
	if (rate === null || rate === undefined || Number.isNaN(rate) || rate < 0) {
		return '—';
	}
	return `${(rate * 100).toFixed(1)}%`;
}

function getNewsletterListLabels(item: EmailLibraryRow) {
	return item.newsletter_lists?.map((term) => term.label).join(', ') || '';
}

function openStats(item: EmailLibraryRow) {
	window.dispatchEvent(
		new CustomEvent('prcWpAdminDataview.pageExtra', {
			detail: { type: 'campaign-stats', payload: item },
		})
	);
}

const VERIFICATION_LABELS: Record<string, string> = {
	verified: __('Verified only', 'prc-email-builder'),
	unverified: __('Unverified only', 'prc-email-builder'),
	all: __('All users', 'prc-email-builder'),
};

function getTypeLabel(recordType: AudienceRecordType): string {
	switch (recordType) {
		case 'newsletter-list':
			return __('Newsletter list', 'prc-email-builder');
		case 'audience':
			return __('Recipient list', 'prc-email-builder');
		case 'job':
			return __('Building', 'prc-email-builder');
		default: {
			const exhaustive: never = recordType;
			return exhaustive;
		}
	}
}

function getStatusLabel(item: AudienceListRow): string {
	const status = item.status;
	switch (status) {
		case 'ready':
			return __('Ready', 'prc-email-builder');
		case 'queued':
			return __('Queued', 'prc-email-builder');
		case 'scanning':
			return __('Building', 'prc-email-builder');
		default: {
			const exhaustive: never = status;
			return exhaustive;
		}
	}
}

function formatDate(value: string | null): string {
	return value ? new Date(value).toLocaleString() : '—';
}

const emailFields = {
	newsletterLists: {
		getValue: ({ item }: EmailArgs) => getNewsletterListLabels(item),
		render: ({ item }: EmailArgs) => (
			<span>
				{getNewsletterListLabels(item) || __('—', 'prc-email-builder')}
			</span>
		),
	},
	sendStatus: {
		getValue: ({ item }: EmailArgs) => item.send_status.label,
		render: ({ item }: EmailArgs) => (
			<SendStatusBadge
				label={item.send_status.label}
				tone={item.send_status.tone}
			/>
		),
	},
	openRate: {
		getValue: ({ item }: EmailArgs) =>
			formatEngagementRate(item?.open_rate),
	},
	clickRate: {
		getValue: ({ item }: EmailArgs) =>
			formatEngagementRate(item?.click_rate),
	},
	stats: {
		getValue: ({ item }: EmailArgs) =>
			rowStatsAvailable(item)
				? __('Available', 'prc-email-builder')
				: __('Unavailable', 'prc-email-builder'),
		render: ({ item }: EmailArgs) => {
			const isAvailable = rowStatsAvailable(item);
			return (
				<Button
					icon={chartBar}
					label={__('View stats', 'prc-email-builder')}
					size="compact"
					disabled={!isAvailable}
					onClick={(event) => {
						event.stopPropagation();
						if (isAvailable) {
							openStats(item);
						}
					}}
				/>
			);
		},
	},
};

const audienceFields = {
	recordType: {
		render: ({ item }: AudienceArgs) => (
			<span>{getTypeLabel(item.recordType)}</span>
		),
	},
	status: {
		render: ({ item }: AudienceArgs) => {
			const label = getStatusLabel(item);
			if (item.recordType !== 'job' || item.scannedUsers === null) {
				return <span>{label}</span>;
			}
			return (
				<span>
					{label}
					{` — ${item.scannedUsers.toLocaleString()} ${__(
						'scanned',
						'prc-email-builder'
					)}`}
				</span>
			);
		},
	},
	count: {
		getValue: ({ item }: AudienceArgs) => item.count ?? 0,
		render: ({ item }: AudienceArgs) => {
			const count =
				item.count === null ? '—' : item.count.toLocaleString();
			if (!isNewsletterList(item) || !item.countSyncedAt) {
				return <span>{count}</span>;
			}
			return (
				<span
					title={`${__('Synced', 'prc-email-builder')} ${formatDate(
						item.countSyncedAt
					)}`}
				>
					{count}
				</span>
			);
		},
	},
	builder: {
		getValue: ({ item }: AudienceArgs) => item.builder ?? OTHER_BUILDER,
		render: ({ item }: AudienceArgs) => (
			<span>
				{isNewsletterList(item)
					? getMailchimpTargetLabel(item)
					: item.builderLabel}
			</span>
		),
	},
	sentCount: {
		getValue: ({ item }: AudienceArgs) => item.analytics.sentCount,
		render: ({ item }: AudienceArgs) => (
			<span>
				{item.recordType === 'job'
					? '—'
					: item.analytics.sentCount.toLocaleString()}
			</span>
		),
	},
	avgOpenRate: {
		getValue: ({ item }: AudienceArgs) => item.analytics.avgOpenRate ?? '',
		render: ({ item }: AudienceArgs) => (
			<span>{formatRate(item.analytics.avgOpenRate)}</span>
		),
	},
	avgClickRate: {
		getValue: ({ item }: AudienceArgs) => item.analytics.avgClickRate ?? '',
		render: ({ item }: AudienceArgs) => (
			<span>{formatRate(item.analytics.avgClickRate)}</span>
		),
	},
	lastSentAt: {
		getValue: ({ item }: AudienceArgs) => item.analytics.lastSentAt ?? '',
		render: ({ item }: AudienceArgs) => (
			<span>{formatDate(item.analytics.lastSentAt)}</span>
		),
	},
	sourceTitle: {
		render: ({ item }: AudienceArgs) => (
			<span>{item.sourceTitle || '—'}</span>
		),
	},
	verification: {
		render: ({ item }: AudienceArgs) => (
			<span>
				{(item.verification &&
					VERIFICATION_LABELS[item.verification]) ||
					'—'}
			</span>
		),
	},
	builtAt: {
		render: ({ item }: AudienceArgs) => (
			<span>{formatDate(item.builtAt)}</span>
		),
	},
	referenceCount: {
		render: ({ item }: AudienceArgs) => (
			<span>
				{isStoredAudience(item)
					? item.referenceCount.toLocaleString()
					: '—'}
			</span>
		),
	},
};

export default { ...emailFields, ...audienceFields };
