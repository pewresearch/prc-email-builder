/**
 * WordPress Dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal Dependencies
 */
import { ANCHORS } from './anchors';

/**
 * Steps of the "Create and send a campaign" module. The first step is on the
 * campaigns list. The other steps are in the campaign editor, so the module
 * continues there after the user creates a campaign.
 *
 * Steps point at anchors that Email Builder renders. The Publish step and
 * the selector fallbacks target core editor markup, which has no anchors.
 *
 * @param {Object} screens        Screens from PHP (`Training::screens()`).
 * @param {Object} screens.list   The campaigns list.
 * @param {Object} screens.editor The campaign editor.
 * @return {Object[]} Steps.
 */
export function campaignSteps({ list, editor }) {
	return [
		{
			id: 'email-create-campaign',
			title: __('Create a campaign', 'prc-email-builder'),
			description: __(
				'Pick a newsletter list to start from its pattern, or choose Create blank.',
				'prc-email-builder'
			),
			anchor: ANCHORS.createCampaign,
			advanceOnClick: true,
			side: 'bottom',
			screens: [list],
		},
		{
			id: 'email-pattern-selector',
			title: __('Choose a pattern', 'prc-email-builder'),
			description: __(
				'Start from a pattern, or continue with a blank canvas. This step is skipped when you started from a list pattern.',
				'prc-email-builder'
			),
			anchor: ANCHORS.patternSelector,
			clickOnNext: { anchor: ANCHORS.patternSelectorDismiss },
			advanceWhenGone: true,
			side: 'bottom',
			screens: [editor],
		},
		{
			id: 'email-canvas',
			title: __('Add content', 'prc-email-builder'),
			description: __(
				'Add content in the canvas like any post. Use the inserter to add blocks.',
				'prc-email-builder'
			),
			side: 'bottom',
			screens: [editor],
		},
		{
			id: 'email-preview',
			title: __('Preview the inbox', 'prc-email-builder'),
			description: __(
				'Open Email Preview from the View menu to check subject, preview text, and the rendered email.',
				'prc-email-builder'
			),
			// The View menu item, or the open preview modal.
			anchor: ANCHORS.preview,
			selector: '[aria-label*="Email Preview"]',
			waitMs: 8000,
			side: 'bottom',
			screens: [editor],
		},
		{
			id: 'email-newsletter-list',
			title: __('Assign a newsletter list', 'prc-email-builder'),
			description: __(
				'Set the newsletter list in Email Settings. Audience and segment then follow that list.',
				'prc-email-builder'
			),
			anchor: ANCHORS.newsletterList,
			side: 'left',
			screens: [editor],
		},
		{
			id: 'email-send',
			title: __('Campaign Setup', 'prc-email-builder'),
			description: __(
				'Audience and segment live in Campaign Setup. Create Mailchimp draft does not send. Send now queues a 10-minute send you can cancel. Do not send from this tour.',
				'prc-email-builder'
			),
			anchor: ANCHORS.campaignSetup,
			// Core's pinned sidebar button, when the sidebar is closed.
			selector: 'button[aria-label="Campaign Setup"]',
			side: 'left',
			disableActiveInteraction: true,
			screens: [editor],
		},
		{
			id: 'email-publish',
			title: __('Publish can send', 'prc-email-builder'),
			description: __(
				'Publishing queues a Mailchimp send when that setting is on. WordPress waits 10 minutes so you can cancel. Do not click Publish until you are ready.',
				'prc-email-builder'
			),
			selector:
				'.editor-post-publish-button__button, .editor-post-publish-panel',
			side: 'bottom',
			disableActiveInteraction: true,
			screens: [editor],
		},
	];
}
