# Cierre de mes

Cada persona cierra su propio mes. No hay aprobaciones. La aplicación está en inglés: aquí los botones
aparecen como se ven en pantalla.

## Calendario de enero de 2027

| Cuándo | Qué pasa |
| --- | --- |
| Del 1 al 31 de enero | Cada persona registra su tiempo. |
| Hasta el 7 de febrero | Cada persona completa enero y lo cierra. Si no, se cierra solo ese día. |
| Del 8 de febrero al 2 de marzo | Revisión. Las horas solo pueden cambiar de proyecto. |
| Desde el 3 de marzo | Definitivo. |

Los plazos acaban al final del día, hora de Madrid. Los meses anteriores a enero de 2027 no se cierran.

## Qué hace cada persona

En el panel de inicio, tarjeta **My assignments**:

- **Close month** cierra un mes terminado. **Close month early** cierra el mes en curso.
- **Reopen month** lo vuelve a abrir, hasta el día 7.
- Con el mes cerrado no se puede crear, borrar ni cambiar tiempo, ni tocar sus días libres.
- Durante la revisión, **Move hours** pasa horas a otro proyecto, enteras o una parte. El total no cambia.

Si alguien registra más horas de las asignadas, la aplicación avisa, pero no lo impide.

## Qué es «Horas sin registrar»

En pantalla: **Missing hours**. Son las horas disponibles del mes menos las registradas. Significa «no
reportado». No se crea ningún registro. El tiempo sin proyecto también cuenta como sin registrar.

Si cambia el calendario, la jornada o los días libres de un mes cerrado, la cifra se recalcula.

## Qué hace el jefe de proyecto

- En la página del proyecto, **Month review** muestra lo asignado y lo registrado por persona.
- **Moved after the close** muestra las horas que han entrado o salido después del cierre.
- En **Profitability**, pestaña **Occupancy**, ve el plan frente a lo real por persona.
- Si algo no cuadra, habla con la persona. El jefe de proyecto no cambia las horas.

## Qué hacen Owner y Admin

- Ven lo mismo que un jefe de proyecto, de todos los proyectos.
- Pueden cambiar cualquier tiempo, también el cerrado. Son los únicos: el rol Manager no puede.
- Si hay que corregir algo después de la revisión, o el total está mal, editan el registro de tiempo
  como siempre.

## Dónde se cambian los plazos

**Profitability**, pestaña **Settings**, apartado **Month closing**:

- **People close their month**: días para cerrar (7).
- **Project review**: días más de revisión (23).
- **First month that closes**: primer mes que se cierra.

Se guarda con **Save closing dates**. Un mes definitivo nunca se reabre.

Una organización creada más adelante no cierra ningún mes hasta que un Owner o Admin elija el primero.

## Antes del primer cierre, una sola vez

1. Crear el proyecto **Staff**, no facturable y con visibilidad **Public**. Ahí se registra el tiempo
   en que no había trabajo.
2. Poner la jornada de cada persona: **Profitability**, **Settings**, apartado **People**, **Working
   week**. Sin jornada no se calculan las horas sin registrar.
3. Revisar el calendario de festivos de cada persona. Las vacaciones se marcan como días libres
   (**Manage days off**), no como tiempo en un proyecto.
4. Comprobar que **First month that closes** es enero de 2027.
