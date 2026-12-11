/**
 * Editor overlay for the Email Builder subscription bits.
 *
 * PHP registration lives in includes/email/bits/. The server projects the bit
 * only while the `email-builder/manage-subscriptions-link` flag is on, and
 * `registerBlockBit()` ignores a name the server did not project.
 */

import { __ } from '@wordpress/i18n';
import { link } from '@wordpress/icons';
import { registerBlockBit } from '@prc/block-bits';

import { ManageSubscriptionsLinkEdit } from './edit';

registerBlockBit('prc-email-builder/manage-subscriptions-link', {
	title: __('Manage subscriptions link', 'prc-email-builder'),
	icon: link,
	edit: ManageSubscriptionsLinkEdit,
});
