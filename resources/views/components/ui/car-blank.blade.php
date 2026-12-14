{{-- Заглушка вместо фото: силуэт ТС на мягком фоне. icon — смысл типа ТС (`Cars\Category::icon()`: фургон, грузовик, прицеп,
     спецтехника, мотоцикл); без него — легковой. Тот же вид у кадра, который не открылся (`lib/photo-fallback.js`). Размер —
     `.car-blank svg` (`h-auto` только снимает размер значка по умолчанию). --}}
@props(['icon' => null])
<span {{ $attributes->merge(['class' => 'car-blank']) }} aria-hidden="true"><x-ui.icon :name="$icon ?: 'cat-car'" class="h-auto"/></span>
