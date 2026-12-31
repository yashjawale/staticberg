/**
 * The plugin's additions to the block editor.
 */
import domReady from '@wordpress/dom-ready';
import { registerAlertControl } from './alert-control';
import { registerAlerts } from './alerts';
import { registerCodeLanguage } from './code-language';
import './style.scss';

// Added before any block is shown; the variations wait until core has registered its blocks.
registerAlertControl();
registerCodeLanguage();
domReady( registerAlerts );
