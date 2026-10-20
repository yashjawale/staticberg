import { createRoot } from '@wordpress/element';
import { ExportApp } from './app';
import './style.css';

const root = document.getElementById( 'staticberg-admin' );
if ( root ) {
	createRoot( root ).render( <ExportApp /> );
}
