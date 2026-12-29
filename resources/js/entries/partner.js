// b2b.xcar.ru — поставщикам. Общие контроллеры названы поимённо: про почту, разбор документов и Мигторг поставщику знать
// незачем (сторож — `scripts/partner-lint.mjs`), поэтому и запасного пути к чужим папкам здесь нет.
import '@oddbird/popover-polyfill';
import { register } from '../core/stimulus';
import { start } from '../core/start';

register(
    import.meta.glob(['../controllers/partner/*_controller.js', '../controllers/kit/{app_reset,autosubmit,avatar,back,banner,copy,day_input,detail,digits,docs,emit,endless,facets,field_clear,file,file_name,live_search,menu,phones,pwa,reload,sheet,table_scroll,theme,timer,toast,value_floor}_controller.js'], { eager: true }),
    import.meta.glob('../controllers/kit/lazy/{combobox,date,passkey,photos}_controller.js'),
);
start();
