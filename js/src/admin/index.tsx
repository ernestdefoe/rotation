import app from 'flarum/admin/app';
import { registerEditorWidgets } from '../common/fofWidgets';

app.initializers.add('ernestdefoe-rotation', () => {
  const a = (key: string) => app.translator.trans(`ernestdefoe-rotation.admin.${key}`);

  // FoF's layout editor lists only widgets the admin registers too.
  registerEditorWidgets(app, 'ernestdefoe-rotation', [
    { key: 'rotationNowPlaying', icon: 'fas fa-headphones', title: () => a('widgets.now_playing') },
    { key: 'rotationTopTracks', icon: 'fas fa-music', title: () => a('widgets.top_tracks') },
    { key: 'rotationTopArtists', icon: 'fas fa-microphone-lines', title: () => a('widgets.top_artists') },
    { key: 'rotationTopListeners', icon: 'fas fa-ranking-star', title: () => a('widgets.top_listeners') },
  ]);
});

export { default as extend } from './extend';
