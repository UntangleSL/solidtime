# Conectar la aplicación de RR. HH.

solidtime puede leer de la aplicación de RR. HH. las personas, su jornada, los festivos y los días libres
aprobados. Solo lee: nunca escribe allí.

## Conectarla (una vez)

1. En Dokploy, abre el proyecto de la aplicación de RR. HH. y copia el valor de su clave de lectura
   (`NOBO_READ_API_TOKEN`).
2. En Dokploy, abre solidtime > Environment, añade una línea `HR_API_TOKEN=` con ese valor, guarda y pulsa
   Deploy.
3. En solidtime, entra en Profitability > Settings. La primera tarjeta es la de RR. HH. Pulsa **Preview**:
   verás quién se añade, quién se enlaza con alguien que ya está y quién se queda fuera. Todavía no cambia
   nada.
4. Si está bien, pulsa **Apply**. Desde ese momento se actualiza sola cada hora.
5. En Members, cambia el rol de quien no sea empleado. La aplicación de RR. HH. no envía los grupos, así que
   todos entran como Employee.

La clave no debe enviarse por chat ni por email. Si se cambia en la aplicación de RR. HH., repite el paso 2.

## Qué pasa después

- **Personas nuevas**: se crean sin contraseña y entran con Microsoft. No reciben ningún email.
- **Personas que se van**: desde el día siguiente a su último día, su jornada es de 0 horas. Nadie se borra ni
  se desactiva solo; eso se hace en Members. A quien se quita o desactiva en solidtime no se le vuelve a añadir.
- **Jornada, festivos y días libres**: se cambian en la aplicación de RR. HH. En solidtime se ven, pero no se
  editan. El objetivo de cada persona sí se fija en solidtime.
- **Becarios y freelance**: no tienen un mínimo de horas. Si allí tienen una jornada, solo sirve de referencia.
- **Días libres puestos a mano antes de conectar**: se mantienen. Bórralos si ya están en la otra aplicación.
- **Quien no tenga jornada allí**: conserva la que tenga en solidtime.

## Si algo falla

La tarjeta dice cuándo fue la última lectura y por qué falló. Un fallo no cambia ni borra nada: solidtime se
queda con los últimos datos buenos y lo intenta otra vez a la hora siguiente.

Para desconectarla, borra `HR_API_TOKEN` y pulsa Deploy. Los datos se quedan y se pueden volver a editar a mano.
