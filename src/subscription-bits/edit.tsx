/**
 * Inline editor for the `prc-email-builder/manage-subscriptions-link` bit.
 *
 * Mounted by Block Bits in a popover when an editor inserts the bit or edits
 * an existing one. The only input is the link text. The link target is not
 * editable: the email resolves it at render time.
 */

import { __ } from '@wordpress/i18n';
import { useCallback, useState } from '@wordpress/element';
import { Button, Flex, FlexItem, TextControl } from '@wordpress/components';
import type { BitEditProps } from '@prc/block-bits';

export function ManageSubscriptionsLinkEdit({
	attributes,
	onCommit,
	onCancel,
}: BitEditProps): JSX.Element {
	const defaultLabel = __('Manage your subscriptions', 'prc-email-builder');
	const [label, setLabel] = useState<string>(attributes.label ?? '');

	const handleCommit = useCallback(() => {
		const trimmed = label.trim();
		onCommit({
			attributes: { label: trimmed },
			innerHTML: trimmed || defaultLabel,
		});
	}, [defaultLabel, label, onCommit]);

	return (
		<div
			className="prc-block-bit-manage-link__editor"
			style={{ minWidth: 300, padding: 16, maxWidth: 400 }}
		>
			<TextControl
				__next40pxDefaultSize
				label={__('Link text', 'prc-email-builder')}
				value={label}
				placeholder={defaultLabel}
				onChange={setLabel}
				help={__(
					"The link goes to the reader's newsletter subscriptions. Leave the text empty to use the default.",
					'prc-email-builder'
				)}
				__nextHasNoMarginBottom
			/>
			<Flex justify="flex-end" gap={2} style={{ marginTop: 12 }}>
				<FlexItem>
					<Button
						__next40pxDefaultSize
						variant="tertiary"
						onClick={onCancel}
					>
						{__('Cancel', 'prc-email-builder')}
					</Button>
				</FlexItem>
				<FlexItem>
					<Button
						__next40pxDefaultSize
						variant="primary"
						onClick={handleCommit}
					>
						{__('Insert', 'prc-email-builder')}
					</Button>
				</FlexItem>
			</Flex>
		</div>
	);
}
