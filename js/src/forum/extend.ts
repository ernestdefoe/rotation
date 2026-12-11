import Notification from 'flarum/common/extenders/Notification';
import Routes from 'flarum/common/extenders/Routes';
import { RecapNotification } from './notifications';

export default [
  // 🚨 Both pages are their own chunks: nothing in them loads on other pages.
  new Routes() //
    .add('rotation.charts', '/rotation', () => import('./pages/ChartsPage'))
    .add('rotation.user', '/u/:username/music', () => import('./pages/MusicPage')),

  new Notification().add('rotationRecap', RecapNotification),
];
