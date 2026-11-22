import { createRoot } from '@wordpress/element';
import App from './App';
import Drawer from './components/Drawer';
import { setDelimiters } from './mathHtml';
import './studio.css';

const settings = window.turgeeStudio || {};
const root = document.getElementById( 'turgee-studio-root' );
const drawer = document.getElementById( 'turgee-studio-drawer' );

if ( root || drawer ) {
	setDelimiters( settings.math?.delimiters );
}
if ( root ) {
	createRoot( root ).render( <App settings={ settings } /> );
}
if ( drawer ) {
	createRoot( drawer ).render( <Drawer settings={ settings } /> );
}
