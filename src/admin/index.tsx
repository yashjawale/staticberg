import { createRoot } from '@wordpress/element';
import { ExportApp } from './app';
import './style.scss';

const root = document.getElementById( 'staticberg-admin' );
if ( root ) {
	createRoot( root ).render( <ExportApp /> );
}
