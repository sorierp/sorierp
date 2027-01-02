<!--
Documentación de SORI
FILE: README.md
-->

<h1>
  <a href="https://github.com/sorierp">Sori ERP</a><br>
  <sub><sup>Sistema de Operaciones y Recursos Integrales</sup></sub>
</h1>

[![status-beta](https://img.shields.io/badge/status-beta-magenta.svg)](https://github.com/sorierp)

Muchos sistemas de gestión empresarial son aplicaciones de escritorio que utilizan una arquitectura cliente-servidor. En los sistemas que dependen de Escritorio remoto, cada equipo cliente abre una sesión en el servidor donde se ejecuta la aplicación. Para habilitar ese acceso, la empresa se ve forzada a instalar Windows Server y a pagar licencias de acceso al servidor (CAL) y licencias de Escritorio remoto (RDS CAL), ambas disponibles por usuario o por dispositivo. Este esquema limita la escalabilidad del negocio. Según la modalidad elegida, cada usuario o equipo que se incorpora añade un costo de licenciamiento, de modo que crecer resulta más caro y la operación diaria sigue dependiendo de una infraestructura de código cerrado.

<b>SORI</b> nace para que los equipos cliente puedan acceder al sistema desde el navegador, independientemente de su ubicación y sin depender de Escritorio remoto. Es un ERP web, modular y de código abierto, diseñado para la planificación y gestión de los recursos empresariales. Se instala en un servidor Linux y reúne ventas, compras, inventario, cartera y contabilidad, entre otros.

<b>SORI</b> incluye herramientas para importar datos de sistemas anteriores y facilitar la migración. Una sola instalación puede atender a varias empresas, cada una con su propio acceso y su propia base de datos.

[<img src="img/sorilogin.png" width="100%" alt="Pantalla de usuario y contraseña de SORI">](https://sorierp.com)

<!-- markdownlint-disable MD033 -->

## REQUISITOS

---

### Compatibilidad

Solo probado en Ubuntu 24.04/26.04 LTS. Otras versiones o distribuciones no están probadas y se usan bajo tu responsabilidad.

### Red

Se necesita acceso a Internet si el instalador debe descargar paquetes.

### Software

| Componente | Descripción |
|---|---|
| Apache 2.4 | Servidor web con PHP como módulo. |
| PHP 8.3 | Con la extensión de base de datos y la línea de comandos. |
| MariaDB 10.11 | Una base de control y una base por cliente. |
| mdbtools | Lee las bases Access anteriores. |

> El instalador agrega los paquetes que falten. Los paquetes ya instalados se reutilizan.

## ESTRUCTURA DEL REPOSITORIO

---

```text
sori/
├── sorisetup.sh                        # instalador, actualizador y desinstalador
├── LICENSE                             # licencia
├── .gitignore                          # excluye registros, configuración y bases de datos
├── img/
│   ├── sorilogin.png                   # captura de la pantalla de ingreso (la usa este README)
│   └── sorilogo.png                    # logo del proyecto
├── bd/
│   ├── demo.mdb                        # empresa de demostración con datos ficticios
│   ├── template.mdb                    # catálogos técnicos que usa la importación de Ágil
│   ├── schema.sql                      # estructura de la base del cliente (sin datos)
│   ├── tables.sql                      # tablas que solo tiene SORI (remisiones, punto de venta y otras); se aplican a cada cliente
│   └── control.sql                     # tablas de control: clientes, usuarios, intentos de ingreso
├── connectors/
│   ├── contract.php                    # contrato único y selector del proveedor de factura electrónica
│   ├── payload.php                     # arma los datos normalizados de una factura guardada
│   ├── factus.php                      # conector del proveedor Factus
│   └── send.php                        # envía una factura guardada y guarda su CUFE
├── tools/
│   ├── sori_imp.php                    # importa bases de datos de PuntoSoftware y Ágil
│   ├── soribk.sh                       # respaldo y restauración de las bases de datos y la configuración
│   ├── sori_env.sh                     # lector de sori.env para el respaldo
│   └── hash.php                        # cifra la clave del usuario admin al instalar
└── web/
    ├── app/                            # código, fuera de la raíz web; una carpeta por módulo
    │   ├── core/                       # lo común: biblioteca, escritura, seguridad, módulos, pantallas generales
    │   ├── invoices/                   # factura de venta, devolución de cliente, impresión
    │   ├── payments/                   # abono recibido en una factura a crédito
    │   ├── purchases/                  # compra, devolución a proveedor, pago a proveedor
    │   ├── inventory/                  # entradas, salidas y traslados
    │   ├── products/                   # productos y servicios con sus precios
    │   ├── contacts/                   # clientes, proveedores y empleados
    │   ├── accounting/                 # comprobantes, bloqueos de período, informes y su exportación
    │   ├── orders/                     # pedido a un proveedor
    │   ├── remission/                  # remisiones y sus devoluciones
    │   ├── expenses/                   # gastos
    │   ├── recaudos/                   # recaudos de tesorería
    │   ├── bonos/                      # bonos prepagados
    │   ├── company/                    # datos de la empresa
    │   └── extras/                     # complementos opcionales; cada uno se activa en sori.env con EXTRAS
    │       ├── service/                # taller: órdenes de trabajo y su paso a factura
    │       ├── registry/               # registro: mesas, horarios y órdenes de mantenimiento
    │       ├── hotel/                  # hotel: habitaciones, reservas, ingreso, folio, salida y rack
    │       ├── payroll/                # nomina: períodos, conceptos, vales de anticipo, liquidación, contabilización y desprendible
    │       └── pos/                    # pos: turnos de caja, ventas, vales, arqueos, tirilla, envío por correo y acta de cierre
    └── public/                         # raíz web
        ├── index.php                   # único punto de entrada
        ├── resources/                  # hoja de estilos y scripts
        ├── img/soriheader.png          # logo del encabezado
        └── img/icons/                  # íconos SVG (Font Awesome Free, CC BY 4.0)
```

### Rutas instaladas adicionales

```text
etc/
├── bak/
│   └── sori/                           # copias del respaldo [0700 root:root]
├── logrotate.d/
│   └── sori                            # rotación semanal de sori.log [0644 root:root]
├── cron.d/
│   └── sori                            # respaldo mensual [0644 root:root]
├── apache2/
│   ├── sites-available/
│   │   └── sori.conf                   # sitio en el puerto 10600 [0644 root:root]
│   └── sites-enabled/
│       └── sori.conf                   # enlace a ../sites-available/sori.conf
└── sori/                               # carpeta de configuración [0750 root:www-data]
    ├── sori.env                        # configuración generada [0640 root:www-data]
    └── connectors.env                  # proveedor de factura electrónica y envío de correos [0640 root:www-data]

var/
├── log/
│   └── sori.log                        # registro del respaldo [0640 root:adm]
└── www/
    └── sori/                           # código instalado [0755 root:root]
        ├── app/
        ├── bd/
        ├── connectors/
        ├── public/
        └── tools/
```

## CÓMO USAR

---

| Comando | Descripción |
|---|---|
| `sudo bash sorisetup.sh` | Muestra el menú. |
| `sudo bash sorisetup.sh --install` | Instala SORI. |
| `sudo bash sorisetup.sh --update` | Instala los paquetes que falten y reemplaza el código. La configuración y los datos de los clientes se conservan. El sitio de SORI queda apagado mientras actualiza; si la actualización falla, sigue apagado hasta repetirla con éxito. El cron de respaldo se pausa y vuelve al terminar. Si hay un respaldo en curso, la actualización se detiene sin cambiar el código. Si falla después de empezar a copiar el código, el cron queda pausado. |
| `sudo bash sorisetup.sh --uninstall` | Desinstala SORI. |
| `sudo bash sorisetup.sh --status` | Muestra el estado: código, configuración, apache2, mariadb, puerto, cron de respaldo y clientes. No cambia nada. |
| `sudo bash sorisetup.sh --demo` | Carga `bd/demo.mdb` como el cliente `demo`, con datos ficticios. Muestra su contraseña una sola vez. |
| `sudo php /var/www/sori/tools/sori_imp.php --client CODIGO --name "NOMBRE" --source ARCHIVO.mdb` | Crea un cliente y copia todos sus datos desde una base Access anterior, tal cual. |
| `sudo php /var/www/sori/tools/sori_imp.php --client CODIGO --name "NOMBRE" --source ARCHIVO.mdb --anonymize` | Solo para demostraciones: reemplaza los datos de identidad y contacto de terceros, y omite los accesos anteriores, el registro de auditoría y las tablas de informes. |
| `sudo php /var/www/sori/tools/sori_imp.php --client CODIGO --name "NOMBRE" --source ARCHIVO.mdb --replace` | Borra primero la base del cliente y la carga de nuevo. |
| `sudo php /var/www/sori/tools/sori_imp.php --client CODIGO --name "NOMBRE" --source CARPETA_DE_AGIL [--datos CARPETA_DATOS]` | El importador detecta el origen: con una carpeta de archivos `.DBF` es Ágil. Crea un cliente con los catálogos técnicos de `bd/template.mdb` y le carga los vendedores, bodegas, terceros (con su ciudad cuando el código está en el catálogo), productos, listas de precios y existencias de la carpeta `COMUNES`. Si encuentra la carpeta de la empresa o se indica con `--datos`, carga los archivos disponibles de ventas, compras, saldos, devoluciones, remisiones y contabilidad por ejercicio. Si Ágil tiene varias empresas (`EMP001`, `EMP002`), `--company 2` importa la segunda; por defecto es la 1. Ágil numera las devoluciones por prefijo y Sori por año: si un número se repite, la segunda toma uno nuevo y su concepto guarda el original. Al final lista las filas que no pudo cargar y por qué. |
| `sudo bash /var/www/sori/tools/soribk.sh` | Respalda ahora las bases de datos y la configuración. |
| `sudo bash /var/www/sori/tools/soribk.sh --restore` | Restaura una copia elegida de la lista. |
| `sudo apt-get remove --auto-remove mdbtools` | Retira el lector de Access cuando terminen las migraciones. |

> El instalador muestra una línea por cada hecho, con el mismo texto en `sorisetup.log`, junto al script. La contraseña del usuario de plataforma `admin` se muestra una sola vez.
> Cada cliente migrado recibe su propio usuario, con el nombre del código del cliente, y su contraseña también se muestra una sola vez.
> Abre `http://127.0.0.1:10600` en el servidor e inicia sesión.
> Desde otro equipo de la red local, usa `http://IP-DEL-SERVIDOR:10600`.
> Solo entran las redes privadas del servidor. Si hay varias, se excluye la que sale a internet. Si la red cambia, ejecuta `sudo bash sorisetup.sh --update`.
> Dentro de la red local no hay HTTPS: las contraseñas y los datos viajan sin cifrar. El instalador no configura el cortafuegos.

> **⚠️ ADVERTENCIA -- Datos de migración:** `--anonymize` reemplaza números de identificación, nombres, direcciones, teléfonos y correos de terceros, y deja en blanco las claves, tokens y licencias de la empresa. Los campos de texto libre, como las notas de factura, no se depuran. Sin `--anonymize`, los datos se copian tal cual, incluidos los números de identificación reales.

### Import DB

| DB | Command |
|---|---|
| PuntoSoftware | `sudo php /var/www/sori/tools/sori_imp.php --client CODIGO --name "NOMBRE" --source /ruta/ARCHIVO.mdb` |
| AgilFE | `sudo php /var/www/sori/tools/sori_imp.php --client CODIGO --name "NOMBRE" --source /ruta/CARPETA_DE_AGIL` |

> Las bases de datos de ambos programas están en `C:\`, que Sori no puede leer. Copia primero el archivo `.mdb` de PuntoSoftware, o la carpeta completa de Ágil (con `COMUNES` y la carpeta de la empresa), a una ubicación Linux, y usa esa ruta en `--source`. Cambia `CODIGO` y `NOMBRE` por los del cliente. El importador muestra una sola vez la contraseña del usuario creado.

> `bd/template.mdb` contiene los catálogos y la configuración que requiere la conversión de Ágil: plan de cuentas, configuración contable, meses, impuestos, formas de pago, tipos de movimiento, departamentos y ciudades. No contiene datos de la empresa ni habitaciones. La empresa, los prefijos de ventas, las bodegas y las formas de pago `5` y `10` proceden de los DBF. Las cuentas para registrar abonos y pagos salen de la caja y el banco de la configuración contable. PuntoSoftware se importa desde el MDB suministrado y `bd/demo.mdb` se usa para el cliente de demostración.

## ALCANCE

---

<table width="100%">
  <tr><th>ALCANCE</th></tr>
  <tr><td><ul><li>Varios clientes en una instalación, cada uno con su acceso y su base de datos.</li><li>La pantalla inicial es el acceso con usuario y clave, con el botón <i>Administrar</i> para soporte técnico. Después de entrar, el cliente ve sus módulos en dos pestañas: <i>Activos</i>, los que tienen registros, e <i>Inactivos</i>, los que están vacíos. La interfaz está solo en español. El botón <i>Fondo oscuro</i> de la cabecera cambia entre fondo claro, el predeterminado, y fondo oscuro; cada navegador recuerda su elección.</li><li>Los módulos listan y buscan sus registros. Las pantallas con clave única abren registros individuales. Escriben el administrador del cliente, el rol editor y los grupos con permiso de grabar. El editor puede crear cotizaciones, facturas de venta (y su anulación), abonos recibidos, devoluciones de clientes, pedidos, compras, devoluciones y pagos a proveedores, terceros, vendedores (crear y editar; no se borran, se desactivan), productos, entradas, salidas y traslados de inventario, órdenes de trabajo, mesas, horarios, órdenes de mantenimiento, comprobantes contables manuales y las operaciones del hotel; todo lo demás es de solo lectura.</li><li>Carga de una empresa desde una base Access anterior, con anonimización opcional.</li><li>Un usuario de plataforma que lista los clientes sin ver sus datos.</li></ul></td></tr>
  <tr><th>FUERA DE ALCANCE</th></tr>
  <tr><td><ul><li>Editar y eliminar los demás registros ya guardados, las notas crédito electrónicas: aún no implementados.</li><li>Asientos contables de entradas, salidas y traslados de inventario y de los vales de caja del punto de venta: aún no implementados.</li><li>Pantallas para crear o editar clientes: los crea la herramienta de migración.</li><li>Recuperación de contraseñas.</li><li>HTTPS: lo aporta el túnel.</li><li>Iniciar sesión con los usuarios anteriores: se copian solo como datos.</li><li>Balanzas: no hay integración.</li><li>Otras monedas distintas del peso colombiano: el cambio se hace a mano.</li><li>Las consultas guardadas de la base anterior, que alimentan sus informes: aún no se migran.</li><li>Las fechas y los importes se conservan como texto, igual que en la base anterior.</li><li>Conciliar al centavo los importes de las facturas enviadas a Factus: el envío no se ha probado con importes de centavos.</li></ul></td></tr>
</table>

## REGLAS DE INTEGRIDAD DEL SISTEMA

---

Estas reglas no tienen opciones para desactivarlas.

| Regla | Qué significa |
|---|---|
| Las existencias son de cero o más | Ningún producto queda con cantidad negativa. |
| El costo unitario es de cero o más | Ningún producto queda con costo negativo. |
| Sin existencias, el valor es cero | Un producto en cantidad 0 no conserva valor en el inventario. |
| Ninguna salida supera lo disponible | No se puede vender ni sacar más de lo que hay, aunque la base anterior lo permitiera. |
| Importes y cantidades se escriben desde 0,01 | Los negativos y los menores de 0,01 se rechazan. |
| Hay máximo 2 decimales | Precios y cantidades con más de 2 decimales se rechazan o se redondean a 2, según la pantalla. El conteo físico y los porcentajes de retención admiten 4. |
| Hay un valor máximo | Precios, costos, cobros, pagos, anticipos y totales de documento llegan hasta 999.999.999.999,99. Un valor mayor se rechaza. |
| Un producto tiene un solo precio por documento | En facturas, cotizaciones y remisiones nuevas, las líneas repetidas de la misma bodega se juntan al guardar. |
| Una cotización tiene una sola factura vigente | Al facturarla desde su ficha, la cotización muestra «Facturada en» y ya no ofrece facturarla. Si dos usuarios lo intentan a la vez, se guarda una sola factura. Si la factura se anula, se puede facturar de nuevo. Las facturas hechas sin usar ese botón, o antes de esta versión, no quedan enlazadas. |
| Un documento no es anterior a su origen | El origen es el documento del que nace otro: remisión, orden de trabajo, factura, compra o causación. Se rechaza la factura anterior a su remisión u orden de trabajo, y el abono, pago o devolución anterior a su factura, compra o causación. Un bono prepagado no se usa en una factura anterior a su emisión. |

Si falta mercancía en el sistema, se corrige el proceso: registrar la compra o hacer el conteo físico. SORI no crea ajustes contables para compensar inventarios inconsistentes.

> Al importar se juntan las líneas de factura repetidas con el mismo precio. Las ventas antiguas con precios distintos se conservan.
>
> Al importar o actualizar, las existencias negativas pasan a 0. La tabla `SORI_EXISTENCIA_NEGATIVA` de la base del cliente guarda los productos para contar.

## CÓMO FUNCIONA

---

### Clientes y separación de datos

<ul><li>La base de control <code>sori</code> guarda los clientes, sus usuarios y los intentos de acceso fallidos.</li><li>Cada cliente tiene su propia base, llamada <code>sori_</code> seguido del código del cliente. Tiene la misma estructura que la base anterior.</li><li>Al iniciar sesión, el usuario queda ligado a un cliente. Desde ese momento, cada página lee solo la base de ese cliente.</li><li>Un cliente desactivado no puede iniciar sesión.</li><li>El usuario de plataforma <code>admin</code> (soporte técnico) no pertenece a ningún cliente. Entra con el botón <i>Administrar</i> de la pantalla inicial, elige el cliente en <i>Clientes</i> y trabaja con todos sus módulos y datos, también con su seguridad.</li><li>La aplicación se conecta a la base con un usuario que puede leer y escribir datos, no cambiar la estructura.</li></ul>

### Protección del ingreso

<ul><li>Las contraseñas se guardan cifradas, nunca en texto plano.</li><li>Tras 5 intentos fallidos desde la misma dirección, el acceso se bloquea 10 minutos.</li><li>Los formularios llevan un token que impide solicitudes enviadas desde otros sitios.</li><li>Una sesión caduca tras 2 horas sin actividad.</li><li>Al cambiar la clave de un usuario se cierran sus sesiones abiertas. Quien cambia la suya sigue dentro.</li><li>Detrás del túnel de Cloudflare, la dirección del visitante se toma del encabezado del túnel.</li><li>Los límites están en <code>/etc/sori/sori.env</code>: <code>SESSION_MAX</code> (segundos, 7200), <code>LOGIN_ATTEMPTS</code> (5), <code>LOGIN_WINDOW</code> (10), <code>LOGIN_DAYS</code> (1) y <code>DETAIL_ROWS</code> (filas por tabla hija, 500). El instalador escribe estos valores por defecto. La actualización nunca toca <code>sori.env</code>; una clave ausente usa su valor por defecto.</li><li>El instalador escribe además <code>TIMEZONE</code>, la zona horaria del servidor, leída con <code>timedatectl</code>. Todas las fechas que Sori escribe la siguen. Si el instalador no puede leer la zona horaria, se detiene. Una clave ausente usa UTC.</li></ul>

### Escritura de registros

<ul><li>Los permisos salen de los grupos del usuario: cada grupo tiene permisos por módulo (consultar, grabar, borrar, imprimir, reimprimir, anular, cambiar bodega y cambiar lista de valor; el punto de venta añade cambiar precio y dar descuento) y el usuario puede lo que alguno de sus grupos permite. Un usuario sin grupos conserva su rol: el administrador del cliente puede todo, el editor puede todo menos administrar la seguridad, cambiar precios en el punto de venta y dar descuentos allí, y los demás consultan e imprimen. El administrador del cliente usa el botón <i>Seguridad</i> para crear usuarios y grupos, marcar permisos y traer los grupos del programa anterior. Solo ve y cambia lo de su cliente. Soporte técnico hace lo mismo en el cliente que tiene abierto. El nombre de usuario es único en toda la instalación. Los usuarios del cliente no ven <i>Administrar</i> ni <i>Seguridad</i>.</li><li>Para dar un rol sin usar la pantalla de seguridad: <code>UPDATE sori_usuarios SET rol='editor' WHERE usuario='NOMBRE';</code> en la base de control.</li><li>El módulo <i>Cotizaciones</i> muestra a un editor el botón <i>Nueva cotización</i>: prefijo, fecha, tercero, forma de pago, vendedor e ítems.</li><li>El servidor calcula todos los totales a partir de los ítems. Nada viene del navegador: el precio de un ítem cambia solo cuando el ítem lo permite, y un descuento se acepta solo cuando el ítem admite descuentos.</li><li>La cotización se escribe en las mismas tablas y con los mismos formatos de texto que la base anterior, así que el programa anterior puede leerla. El número es el siguiente de su prefijo, y dos usuarios nunca reciben el mismo.</li><li>Cada cotización se guarda en una sola transacción con una línea en la tabla de auditoría. Si algo falla, no se guarda nada.</li><li>El módulo <i>Facturas</i> tiene un botón <i>Nueva factura</i> con el mismo formulario. Antes de guardar, el servidor aplica las reglas que la empresa tiene activas: mes o día contable bloqueado, cupo de crédito, facturas vencidas, venta bajo el costo y existencias.</li><li>El número de la factura es el siguiente de su prefijo. Cuando el prefijo tiene rangos de resolución, el número debe caer dentro de un rango vigente, y aparece un aviso cuando quedan pocos números. En <i>Resoluciones</i>, la ficha de cada prefijo permite registrar, renovar y corregir la resolución.</li><li>Guardar una factura también actualiza los totales de inventario. Cuando la empresa contabiliza en línea, crea el documento contable con el mismo número: ingreso, impuesto, costo, inventario y la cuenta de caja, de banco o de crédito. Cualquier otra forma de pago no tiene una cuenta verificada y se rechaza. Una empresa que contabiliza por lotes no recibe documento. Si el prefijo no tiene configuración contable para los artículos, la factura se guarda sin documento y un aviso lo indica. Se rechaza si lleva bono, viene de un apartado o de un folio del hotel, o mezcla artículos con y sin configuración.</li><li>Factura electrónica: cada instalación elige su proveedor en <code>/etc/sori/connectors.env</code> (<code>PROVIDER=factus</code> y las claves <code>FACTUS_*</code>). Con un proveedor elegido, la factura muestra <i>Enviar factura electrónica</i>: se envía, se guarda su CUFE y ya no se puede anular. Sin proveedor, la factura no se envía a la autoridad tributaria. Hoy solo existe el conector de Factus; las notas crédito electrónicas no están implementadas.</li><li>Desde la factura, <i>Imprimir factura</i> abre la pantalla de formato: POST (tirilla de 80 mm), media carta o carta. Si la empresa maneja registradora, pregunta el valor recibido y muestra el cambio. La factura se abre en una pestaña nueva para imprimirla o guardarla como PDF, y queda marcada como impresa.</li><li>Una factura sin abonos, sin devoluciones y sin número electrónico se puede anular desde su página. Sigue en el listado con sus líneas y su total, marcada como anulada; las existencias se restituyen y su documento contable se elimina. Un mes contable bloqueado lo impide.</li><li>En una factura a crédito, <i>Registrar abono</i> abre el formulario del abono: fecha, valor, cuenta y prefijo del abono. El valor no puede superar el saldo, que es el total menos abonos y devoluciones. El número del abono es el siguiente de su prefijo y actualiza el valor pagado. Cuando la empresa contabiliza en línea y el prefijo tiene configuración contable, el abono crea su documento; de lo contrario se guarda y un aviso lo indica. Los descuentos y las retenciones en un abono no están soportados.</li><li>Un abono, un pago a proveedor, un recaudo directo o un bono mal digitado se anula desde su ficha, con el permiso de anular. Conserva su número, queda en cero y se borra su asiento contable. La factura o la compra vuelve a deberse. No se anula si el mes está bloqueado o si el movimiento ya está conciliado con el banco. Tampoco un anticipo de hotel, un bono ya usado o un pago de una compra con saldo a favor.</li><li>En una factura, <i>Devolución de cliente</i> pide la fecha, la forma de pago y la cantidad de cada ítem a devolver. No puede superar lo vendido y aún no devuelto. La devolución se numera por su tipo, los ítems vuelven a las existencias y, cuando la empresa contabiliza en línea, el documento contable debita las devoluciones en ventas y el impuesto y acredita la forma de pago. Si el artículo tiene costo, además debita inventario y acredita costo de ventas, con las cuentas de la venta. En una factura a crédito la devolución siempre descuenta la deuda. Resta la parte del descuento y reversa la misma proporción de las retenciones. Se rechaza una factura enviada electrónicamente. Si el prefijo de la factura no tiene configuración contable, la devolución se guarda sin documento y un aviso lo indica; dejar el valor como saldo a favor sí la exige.</li><li>El módulo <i>Compras</i> tiene un botón <i>Nueva compra</i>: tipo de compra, fecha, proveedor, número de la factura del proveedor, forma de pago, porcentaje opcional de retención en la fuente y hasta ocho ítems con cantidad, costo unitario e impuesto. La misma factura de un proveedor no se puede ingresar dos veces. Los ítems entran a las existencias, se actualiza el último costo de compra de cada ítem y, cuando la empresa contabiliza en línea, el documento contable debita las cuentas de inventario y el impuesto y acredita la cuenta del proveedor menos la retención. Si el tipo de compra no tiene configuración contable para los artículos, la compra y su devolución se guardan sin documento y un aviso lo indica. Cada compra actualiza el costo promedio; anularla o devolverla lo recalcula con las existencias que quedan. Cada ítem admite un descuento. El flete y las otras retenciones no están soportados.</li><li>En una compra, <i>Devolución a proveedor</i> devuelve parte o todos los ítems. No puede superar lo comprado y aún no devuelto, ni las existencias disponibles. Los ítems salen de las existencias y el documento contable es el reflejo de la compra, devolviendo la retención. En una compra a crédito la devolución siempre descuenta la deuda; en las demás se elige la forma de pago.</li><li>El módulo <i>Remisiones</i> registra mercancía que sale de la bodega sin facturar todavía: fecha, tercero e ítems, con el precio de ese momento. Descuenta existencias como una factura y no genera documento contable. Desde la remisión, <i>Facturar esta remisión</i> abre la factura con los ítems pendientes. En <i>Remisiones del cliente</i> se pueden seleccionar varias y pulsar <i>Cargar pendientes</i>. Se puede facturar solo una parte. Dos remisiones con precios distintos de un mismo producto se facturan por separado. Cada ítem toma el precio, el descuento, el costo y la bodega de su remisión sin volver a descontar existencias. <i>Devolver mercancía</i> regresa a la bodega lo que aún no se ha facturado. Se anula mientras nadie haya facturado ni devuelto de ella. Anular una factura hecha desde remisión devuelve la cantidad a la remisión. El informe <i>Remisiones pendientes</i> lista lo que falta por facturar. Usa tres tablas propias de SORI (<code>SORI_REMISION</code>, <code>SORI_REMISIONDET</code>, <code>SORI_REMISIONFAC</code>), que el programa anterior no conoce.</li><li>Una cotización se factura desde su ficha con <i>Facturar esta cotización</i>: abre la factura con sus ítems y el cliente; la cotización no cambia. Facturar una cotización o una orden de trabajo exige además consultar ese módulo; facturar un folio del hotel exige grabar en el hotel. Buscar o cargar un pedido en una compra exige consultar pedidos. <i>Cambiar precios de una lista</i> (en Productos) sube o baja una lista por un porcentaje, con redondeo y vista previa antes de aplicar. <i>Conteo físico</i> (en Inventario) muestra las existencias de una bodega, recibe lo contado y guarda la diferencia como entrada por ajuste o baja, al costo promedio.</li><li>La factura admite una <i>retención en la fuente</i> opcional (porcentaje del valor sin IVA): el cliente paga la factura menos la retención y el asiento la debita en la cuenta de retención del prefijo; sin esa cuenta la factura se rechaza. <i>Conciliación</i> compara libros contra extracto: se elige una cuenta de banco o caja y un corte, se marcan los movimientos que aparecen en el extracto y la pantalla muestra el saldo en libros, lo pendiente y el saldo esperado en el extracto. <i>Contabilidad</i> tiene el <i>Cierre del ejercicio</i>: un documento (tipo 99) que cancela las cuentas de resultados y lleva la utilidad a la 3605 o la pérdida a la 3610; se borra para volver a cerrar (exige el permiso de borrar), y el estado de ganancias y pérdidas lo ignora. Informes nuevos: documentos descuadrados, movimientos sin tercero, movimientos sin centro de costo, documentos anulados, compras por proveedor, edades de cuentas por pagar y gastos pagados.</li><li>El módulo <i>Gastos</i> causa y paga los gastos diarios con las tablas del programa anterior (<code>T123</code>, <code>T125</code> a <code>T131</code>). <i>Conceptos</i> crea un concepto del año y fija sus cuentas: gasto, cuenta por pagar y banco o caja. <i>Nueva causación</i> registra lo que se debe a un tercero y crea el documento contable 21; <i>Pagar</i> la paga completa desde un banco o caja, y crea el documento 22. El <i>pago directo</i> sirve para un concepto que no se causa. Una causación pagada no se anula: se anula primero el pago, que vuelve la causación a pendiente. La causación admite un IVA descontable (porcentaje entero) y las retenciones del programa anterior que sean un porcentaje del valor; en <i>Conceptos</i> se fija la cuenta del IVA y la de cada retención. El neto a pagar es el valor más el IVA menos las retenciones. El reteIVA es el 15 % del IVA y se marca en la causación; su cuenta se fija en <i>Conceptos</i>. Una retención asumida se contabiliza como deuda con la DIAN y como gasto adicional, y no se le resta al proveedor.</li><li>Ágil: las presentaciones de un producto que tienen precio propio (la caja, el rollo) se importan como productos aparte, con el nombre del producto y la unidad. Cada una tiene su propia existencia: vender una no descuenta el producto base. Las presentaciones sin precio propio no se importan.</li></ul>

### Módulos

| Área | Módulos |
|---|---|
| Catálogos | Terceros, Vendedores, Productos |
| Ventas | Facturas, Resoluciones, Remisiones, Cotizaciones, Pedidos, Mesas, Bonos |
| Almacén | Compras, Inventario, Traslados, Solicitudes |
| Tesorería | Cobros, Pagos, Gastos, Recaudo, Créditos, Conciliación |
| Contabilidad | Contabilidad, NIIF, Exógena, Depreciación, Presupuesto, Vencimientos |
| Personal | Nómina, Horarios |
| Servicios | Taller, Mantenimiento, Hotel, Certificados |

### Etiquetas de código de barras

| Tema | Descripción |
| --- | --- |
| Etiquetas | En **Productos**, «Etiquetas de código de barras». Se escribe un producto por línea, con su código y la cantidad. Cada etiqueta de 50 x 30 mm trae nombre, código de barras y precio de la lista 1. Usa el primer código de barras del producto o, si no tiene, su código. Un código con letras admite hasta 11 caracteres; uno de solo números, hasta 20. Máximo 500 por impresión. Exige el permiso de grabar en Productos. |

### Informes y contabilidad manual

| Función | Descripción |
|---|---|
| Informes | Abra **Informes** para consultar ventas facturadas (por período, cliente, vendedor, tipo de producto y factura), cartera, existencias, kardex, cuentas por pagar, ventas por forma de pago, entradas y salidas de inventario, cierre de caja, informe diario, comisiones de vendedores y compras por fecha. El <b>Consultador</b> permite armar consultas de solo lectura sobre las tablas del cliente, guardarlas y descargarlas en CSV. Filtre por fechas o código según el informe. Descargue el resultado en Excel o PDF. |
| Devolución con descuento o retención | La devolución de un cliente resta la parte del descuento y reversa la misma proporción de las retenciones de la factura. Al cliente se le devuelve, o se le baja de la deuda, el valor neto. |
| Saldos a favor | Si un cliente devuelve una factura a crédito que ya pagó, la cartera lo muestra «A favor del cliente», en negativo. En **Cobros**, «Nuevo abono», esa factura ofrece «Devolver al cliente». Si un proveedor debe dinero por una devolución, **Pagos**, «Nuevo pago a proveedor», ofrece «Guardar reintegro». Para usar el saldo en otra factura, se registra la devolución del dinero y luego el abono, por la misma cuenta. |
| Recordatorio de cobro | En «Edades de cartera» o «Estado de cuenta», con el documento del cliente, si tiene facturas vencidas aparece «Enviar recordatorio». Le envía por correo cada factura vencida, sus días y el saldo. El correo del cliente se puede cambiar antes de enviar. Exige el permiso de imprimir informes y `MAIL_URL` y `MAIL_KEY` en `connectors.env`. No envía mensajes de texto ni envíos automáticos. |
| Informes contables | El libro auxiliar lista los movimientos contabilizados. El balance de prueba y el balance general llegan hasta la fecha final e incluyen los saldos de años anteriores. El resultado de un año sin cerrar aparece como «Resultado de ejercicios anteriores sin cerrar». <b>Ingresos vs gastos</b> muestra por mes los ingresos, costos, gastos y la utilidad del período. |
| Comprobantes manuales | Un editor puede registrar un comprobante equilibrado con tipos de documento manual activos y cuentas de movimiento. |
| Año nuevo | La primera vez que se abre un cliente en un año nuevo, Sori copia del año anterior el plan de cuentas, los conceptos de gasto y la configuración contable. El presupuesto empieza en cero. No hace falta registrar saldos iniciales. Si existe un comprobante de tipo inicial con fecha 01/01 y solo cuentas de balance, los saldos empiezan en ese comprobante. |
| Períodos contables | Un editor puede cerrar o reabrir un mes y bloquear o desbloquear un día. Ambos controles se aplican a las operaciones que verifican el período contable. |

### Nómina

| Función | Descripción |
|---|---|
| Vales de anticipo | En **Nómina**, «Vales de anticipo». Primero se configuran una vez el tipo de documento, la cuenta de salida y un concepto deducido de valor cero (por ejemplo «Descuento de anticipo»). La cuenta crédito de ese concepto, en «Parametrización contable», es la de anticipos a trabajadores. Cada vale pide funcionario, período, valor (sin puntos de miles) y motivo; registra la salida del dinero con fecha de hoy, suma el valor al descuento del período y se puede imprimir. Varios vales se acumulan. Ese descuento no se cambia desde «Novedades»: se anula el vale. Un período bloqueado o contabilizado no admite vales ni anulaciones. Después de un vale hay que liquidar de nuevo; si no, Sori no deja contabilizar. |

### Taller, mantenimiento, mesas y horarios

| Función | Descripción |
|---|---|
| Taller | Un editor crea una orden de trabajo con cliente, vehículo y conceptos; la edita o la anula mientras no tenga factura. El valor solo cambia en los conceptos con precio libre; los demás van al precio de lista. Con el trabajo entregado y marcada para facturar, **Facturar esta orden** abre una factura nueva con sus conceptos. Al guardar la factura la orden queda ligada a ella; si la factura se anula, la orden vuelve a quedar libre. |
| Técnicos | En **Taller**, «Técnicos», se da a cada técnico su porcentaje habitual. La orden guarda el técnico y el porcentaje acordado, que no cambia si después cambia el habitual. El informe «Estimación de comisiones de técnicos» suma por técnico y fecha de factura lo ganado sobre las líneas de tipo Servicio, con descuentos aplicados y sin IVA. Lo devuelto se resta solo si el acuerdo descuenta devoluciones. Una factura anulada saca la orden del informe hasta que se facture de nuevo. El pago se registra aparte. |
| Mantenimiento | Un editor registra, edita y borra órdenes de mantenimiento con número automático. El total es la suma de mano de obra y materiales. |
| Mesas | Un editor crea, edita y borra las mesas por ambiente y zona. |
| Horarios | Un editor registra una entrada o salida de un empleado; la fecha y la hora las pone el servidor. Un registro no se edita, solo se borra. |

### Hotel

| Función | Descripción |
|---|---|
| Panel | Muestra cada habitación por color: gris libre, rosado reservada, azul ocupada, rojo en limpieza y amarillo en mantenimiento. Un editor cambia a mano entre libre, limpieza y mantenimiento; reservada y ocupada cambian con la reserva y el ingreso. También agrega habitaciones. Una empresa sin datos de hotel empieza con cinco tipos de habitación, la clase estándar y dos planes sin tarifa: el valor por noche se escribe en la reserva. |
| Reservas | Un editor reserva una o varias habitaciones con plan, cliente, fechas, hora de llegada, adultos, niños y valor por noche. Si no escribe el valor, sale de la tarifa del plan. No deja reservar dos veces la misma habitación en fechas que se cruzan. Una reserva vigente se anula; no se edita. Si ya llegó parte de las habitaciones, **Anular las que no llegaron** libera las demás. |
| Ingreso | Con o sin reserva. Una habitación reservada admite un ingreso cuyas fechas no se crucen con sus reservas. Todos los huéspedes deben quedar registrados: su cantidad debe ser igual a adultos más niños, y cada uno debe existir en Terceros. El ingreso abre el folio y deja la habitación ocupada. |
| Anular ingreso | Un ingreso hecho por error se anula desde el folio mientras no tenga cargos ni anticipos. Exige el permiso de anular. La habitación y la reserva vuelven a quedar disponibles. Se rechaza si otra reserva ya tomó esas noches. |
| Folio | Reúne los cargos de la habitación: el alojamiento de cada noche (un cargo por día, a mano o con la **auditoría nocturna** del panel) y los consumos. Un folio admite un solo precio por producto. Los anticipos son abonos del folio sin factura. El estado de cuenta muestra cargos, anticipos y saldo. |
| Salida | Cierra el folio con una factura que lleva sus cargos, cruza los anticipos con la factura (exige una forma de pago a crédito) y deja la habitación en limpieza. El saldo se paga con un abono a la factura. Si el anticipo supera la cuenta, el sobrante queda a favor del cliente y se devuelve en **Cobros**. |
| Rack | Calendario de 31 días por habitación con reservas, ingresos, salidas, limpieza y mantenimiento. |

> Los consumos se cargan al folio con el precio de la lista 1; no descuentan inventario. Un anticipo se contabiliza como un abono: entra a caja o banco y baja la cuenta del cliente. Los tipos, clases, tarifas y planes de habitación llegan con la migración.

### Punto de venta

| Función | Descripción |
|---|---|
| Prefijo de ventas | Se elige la primera vez que se abre el punto de venta. Después lo cambia el administrador en «Prefijo de ventas». Un aviso indica si el prefijo no tiene configuración contable. |
| Turno | El cajero abre el turno con la base del cajón y lo cierra contando el efectivo. |
| Vales | Registran dinero que entra o sale del cajón sin una venta: a quién, por qué y cuánto. Se imprimen. Una salida no puede superar el efectivo del cajón. Con permiso de anular, se anula un vale del turno abierto. No generan asiento contable. |
| Arqueo | Cuenta el efectivo sin cerrar el turno e imprime el esperado, el contado y la diferencia. |
| Corte X | Imprime las ventas y el efectivo del turno abierto. No lo cierra. |
| Cierres anteriores | Lista los 100 cierres y arqueos más recientes para reimprimirlos. |
| Venta | Los artículos se agregan por código de barras, código o nombre. Admite varias fuentes de pago y calcula el cambio. Si la venta se rechaza, la pantalla conserva lo digitado. |
| Cantidad y precio | La cantidad se escribe o se cambia con − y +. El precio se cambia solo si el producto permite cambiarlo al facturar. |
| Descuento | En pesos por artículo, solo si el producto permite descuento. Incluye IVA: baja la base y el IVA de la línea. Al devolver el artículo se resta su parte del descuento. |
| Lista de precios | Se elige por artículo cuando hay más de una lista. Exige el permiso de cambiar lista de valor en Facturas. |
| Venta en espera | Guarda la venta en pantalla para recuperarla después. Queda en ese navegador, no en el servidor. Al recuperarla se leen de nuevo los precios y las existencias. |
| Cliente | Sin cliente, la venta queda a nombre del consumidor final configurado. Con un cliente de la lista, la tirilla muestra su nombre y documento. |
| Vendedor | Es opcional. Solo se ofrecen los vendedores activos. |
| Crédito | Se elige el plazo y es obligatorio un cliente distinto del consumidor final. No recibe dinero: la factura queda en cartera y se paga en **Cobros**. Aplican las validaciones de cupo y facturas vencidas de la empresa. |
| Bono | Se paga con un bono prepagado del cliente: número y valor. El resto se paga con una sola fuente. No se usa en ventas a crédito ni sin cliente dueño del bono. Exige el permiso de consultar Bonos. |
| Devolución | «Devolver una venta» abre la devolución de cliente con el prefijo del POS. En una venta con bono, el reintegro se reparte entre el bono y el otro medio; del efectivo del turno solo sale la parte en efectivo. |
| Saldo a favor | En la devolución de una venta pagada, «Dejar saldo a favor (bono)» no devuelve dinero: crea un bono por el valor devuelto, que se cobra como cualquier bono. Exige un cliente registrado distinto del consumidor final, permiso para crear bonos, contabilización en línea y una subcuenta de 280505 con movimiento. |
| Apartados | Con un cliente y un primer abono, los productos quedan reservados al precio acordado. Se imprime un recibo que no es factura. Las unidades apartadas no se pueden vender ni remisionar. Los abonos y la devolución usan el turno abierto. Al pagar el total, «Facturar y entregar» genera la factura. Si el cliente desiste, «Anular y devolver» (permiso de anular) devuelve lo abonado por la misma fuente. Cada abono queda como anticipo de clientes (cuenta 280505). Exige contabilización en línea, esa cuenta y un tipo de recibo de caja activo. La factura de un apartado no se anula: se registra una devolución. |
| Precio y descuento | El cajero cambia un precio solo si su grupo tiene «Cambiar precio en POS» y el producto admite precio libre. Da un descuento solo con «Dar descuento en POS» y si el producto lo admite. El servidor rechaza lo demás. El administrador tiene ambos permisos; nadie más sin un grupo que los dé. En una mesa, lo que guardó un usuario autorizado se cobra igual, mientras no se reduzca la cantidad con descuento. |
| Propina | Viene apagada. El administrador la activa dentro de «Prefijo de ventas», en «Propina voluntaria», eligiendo una cuenta de pasivo (por ejemplo 281505). Al cobrar, «Sugerir 10 %» calcula la propina y el cajero la puede cambiar o dejar vacía. No suma a la venta ni al IVA: queda como deuda en la cuenta elegida y sale aparte en la tirilla y en el cierre de caja. Se paga con la forma de pago elegida, que debe tener cuenta contable. No se usa en ventas a crédito. La entrega al personal se registra con un comprobante contable. |
| Mesas | Si hay mesas creadas en **Mesas**, el punto de venta muestra la lista. «Guardar pedido» deja el pedido en la mesa y cualquier equipo lo puede abrir. «Guardar y enviar a cocina» imprime una comanda solo con lo nuevo; lo quitado sale como «ANULAR». «Cuenta previa» guarda e imprime el total para el cliente, sin facturar. Al cobrar, la mesa queda libre. Si otro equipo cambió el pedido, el cobro se rechaza y se abre la mesa de nuevo. Cada mesero usa su usuario con un turno abierto. |
| Borrar venta | El botón o la tecla F7 vacían la venta en pantalla, previa confirmación. |
| Tirilla | De 80 o 58 mm, según se elija en cada caja. Muestra el código de cada producto, el total en letras y el logo del cliente, si lo tiene. Al final imprime «Pie de factura 1» y «Pie de factura 2» de **Empresa**; ahí se escriben la condición de IVA y retención y los datos del proveedor del software. |
| Cajón de dinero | SORI no lo abre por sí mismo: el navegador no puede enviar órdenes a la impresora. Si el cajón va conectado a la impresora de tirillas, active en el controlador de esa impresora la opción de abrir el cajón al imprimir; su nombre cambia según el modelo. El cajón se abre con cada tirilla impresa, también en ventas que no son en efectivo. |
| Tirilla por correo | En la pantalla de la tirilla, un campo con el correo del cliente y el botón «Enviar por correo». Se puede escribir otro correo. Exige el permiso de imprimir de POS. El botón solo aparece si `connectors.env` tiene `MAIL_URL` (`https://`) y `MAIL_KEY`: la dirección del servicio de correo y la clave de esta instalación. SORI envía la venta y el logo a ese servicio, que manda el correo. |
| Logo de la tirilla | Dentro de «Prefijo de ventas», el administrador del cliente carga una imagen PNG o JPG, de hasta 200 KB y 1000 x 1000 píxeles, o la quita. Se guarda en la base de control: una base de cliente nueva no la borra. |
| Búsqueda de productos | Muestra existencias y el proveedor de la última compra no anulada de cada producto. |
| Accesos | Clientes, productos, vendedores, anulación y reimpresión de ventas, cobros, ventas del día por forma de pago y cierre de caja. Cada acceso exige su permiso y abre en otra pestaña. |

### Conectores: Bring Your Own Provider

<ul><li>SORI no es un proveedor tecnológico de factura electrónica. Cada instalación elige el suyo y puede traer su propio conector.</li><li>SORI calcula los impuestos y los totales y arma un documento normalizado con la factura, la resolución, el emisor, el cliente, las líneas y los totales. Si falta un dato legal, rechaza el envío y lista los campos que faltan.</li><li>El conector traduce ese documento al formato de su proveedor, lo envía y devuelve el estado, el CUFE, el XML y el PDF. También responde si el proveedor ya tiene una factura.</li><li>Los conectores viven en la carpeta <code>connectors/</code>, fuera de la carpeta pública del sitio. Sus claves van en <code>/etc/sori/connectors.env</code>, separado de <code>sori.env</code>. El instalador crea ese archivo vacío, con propietario root, grupo www-data y permisos 640.</li><li>Para traer su propio conector, copie <code>connectors/factus.php</code> como modelo, ajústelo al formato de su proveedor y escriba su nombre en <code>PROVIDER</code> con las claves que necesite. El nombre usa solo letras minúsculas. El contrato está en <code>connectors/contract.php</code>.</li><li>Con <code>PROVIDER</code> vacío, la factura electrónica está apagada y la ficha de la factura no muestra el botón de envío.</li></ul>

| Conector | Proveedor | Claves de `connectors.env` | Estado |
|---|---|---|---|
| `factus` | Factus | `FACTUS_ENV` (`sandbox` o `production`), `FACTUS_URL` (opcional, reemplaza a `FACTUS_ENV`), `FACTUS_CLIENT_ID`, `FACTUS_CLIENT_SECRET`, `FACTUS_USER`, `FACTUS_PASSWORD` | Disponible. Probado contra un servidor simulado; falta probarlo en el sandbox real de Factus. |
| `facture` | Facture (ESTELA); lo usa PuntoSoftware por defecto | — | Pendiente. |
| `comfiar` | Comfiar (APG Consulting); lo usa Ágil por defecto | — | Pendiente. |

Factus debe tener un rango activo que coincida con la resolución, el prefijo y el número de la factura en SORI. El conector envía el ID del rango si está vigente y su campo `current` coincide con el número local. Factus define `current` como el próximo consecutivo. Si el rango está vencido o el número difiere, SORI consulta la factura en Factus para recuperar un envío anterior. SORI guarda el CUFE cuando coinciden número, referencia y resolución. Factus recibe los precios con dos decimales; la diferencia con el total de la factura viaja en su campo de redondeo.

Mientras una factura se envía, nadie puede anularla, devolverla ni enviarla otra vez. Si Factus no confirmó un envío, SORI le pregunta si tiene la factura antes de anularla o devolverla. Si la tiene, pide enviarla de nuevo para guardar el CUFE.

> **⚠️ ADVERTENCIA -- En construcción:** los conectores de factura electrónica están en desarrollo. Hoy solo funciona el de Factus y solo para facturas de venta: las notas crédito electrónicas aún no están implementadas. Una factura enviada con CUFE ya no se puede anular. Pruebe siempre en el sandbox del proveedor antes de usar producción.

### Migración

<ul><li>El importador acepta dos orígenes y detecta cuál es: una base Access (<code>.mdb</code>) de PuntoSoftware, que se copia tal cual, o una carpeta de archivos <code>.DBF</code> de Ágil, de la que carga maestros y existencias iniciales, además de los documentos y la contabilidad disponibles en la carpeta de empresa, con el nombre de sus tipos de comprobante. Esos tipos quedan inactivos: no se ofrecen para comprobantes nuevos. El comprobante de cierre de Ágil (<code>ZZZ</code>) se carga como el cierre de SORI (<code>99</code>). No se admite ningún otro origen.</li><li>Comando: <code>sudo php /var/www/sori/tools/sori_imp.php --client CODIGO --name "NOMBRE" --source ARCHIVO.mdb</code></li><li>Crea la base del cliente con toda la estructura anterior, 305 tablas, y carga las filas de la empresa elegida. Las filas de otras empresas del mismo archivo se omiten. Usa <code>--company</code> para elegir la empresa; por defecto es 1.</li><li>Cada tabla se copia tal cual, incluidos los usuarios anteriores, el registro de auditoría y las tablas de trabajo de informes. No se omite nada.</li><li>En bases Access, <code>--anonymize</code> reemplaza cada número de identificación por uno nuevo. La opción se rechaza para archivos de Ágil. Se usa el mismo número en todas las tablas, así que las facturas siguen coincidiendo con sus terceros. Se omiten los usuarios anteriores, el registro de auditoría y las tablas de informes.</li><li>Si una fila, una columna o una tabla no se puede cargar, se informa y el código de salida no es cero.</li><li>Muestra las filas cargadas por tabla.</li><li>Si la base del cliente ya existe, la herramienta se detiene. <code>--replace</code> la borra primero.</li><li>Crea el usuario del cliente y muestra su contraseña una sola vez.</li></ul>

### Empresa de demostración

<ul><li><code>bd/demo.mdb</code> contiene una empresa ficticia, «EMPRESA DEMO S.A.S.», con operaciones de ejemplo:</li></ul>

- Ventas: 39 facturas, cotizaciones pendientes y facturadas, remisiones, devoluciones, abonos y bonos.
- Compras e inventario: compras de contado y crédito, pedidos, solicitudes de precio, pagos, devoluciones, ajustes, traslados y 13 artículos (12 productos y un servicio).
- Contabilidad: comprobantes, cartera, conciliación, créditos, presupuesto, depreciación, certificados y un comprobante NIIF.
- Nómina: dos funcionarios, novedades, liquidaciones, contabilización integral y un adelanto.
- Punto de venta: dos turnos cerrados, pagos mixtos, vales, arqueo, propina, apartado con abonos y mesas con una comanda abierta.
- Hotel y servicios: habitaciones, reservas, huésped alojado, cargos, anticipos, órdenes de taller, mantenimiento y servicios con comisión de técnico pendiente de pago.
- Registro: marcas de horario y un vencimiento tributario ficticio, sin validez oficial.

<ul><li><code>sudo bash sorisetup.sh --demo</code> carga la empresa como cliente <code>demo</code>, tras instalar SORI. Ingresa con el usuario <code>demo</code> y la contraseña que se muestra una sola vez.</li><li>Los datos son ficticios. Las operaciones registradas tienen su contabilidad correspondiente. Los complementos se muestran según la configuración <code>EXTRAS</code>.</li><li><code>--demo</code> reemplaza el cliente <code>demo</code> cada vez que se ejecuta. La contraseña no cambia al recargar.</li></ul>

### Configuración

El instalador escribe `/etc/sori/sori.env` con estas claves:

| Clave | Descripción |
|---|---|
| `DB_SOCKET`, `DB_NAME`, `DB_USER`, `DB_PASS` | Conexión a la base de control. `DB_HOST` es opcional (`127.0.0.1` por defecto) y solo se usa si `DB_SOCKET` está vacío. |
| `TIMEZONE` | Zona horaria del servidor; las fechas siguen el lugar donde trabaja la empresa. |
| `EXTRAS` | Complementos activos, separados por coma: `hotel`, `nomina`, `taller`, `pos` (punto de venta; no se activa por defecto) y `registro` (mesas, horarios y mantenimiento). El instalador escribe todos menos `pos`. Quitar uno oculta su módulo y sus pantallas. Sin la clave no hay complementos. |
| `SESSION_MAX` | Segundos sin actividad antes de cerrar la sesión (7200 por defecto). |
| `LOGIN_ATTEMPTS`, `LOGIN_WINDOW`, `LOGIN_DAYS` | Intentos fallidos permitidos (5), ventana en minutos (10) y días que se conservan los intentos (1). |
| `DETAIL_ROWS` | Filas máximas de cada lista dentro de una pantalla de detalle (500). |
| `BACKUP_DIR` | Carpeta de los respaldos; debe ser `/etc/bak/sori`. |

### Respaldo

<ul><li>El respaldo guarda un volcado de la base de control y de cada base de cliente, la carpeta <code>/etc/sori</code>, el sitio de Apache y el código instalado, en un solo archivo zip.</li><li>Las copias van a <code>/etc/bak/sori</code>. Se conservan las tres más recientes.</li><li>Una entrada mensual de cron, <code>/etc/cron.d/sori</code>, lo ejecuta. La actualización lo ejecuta antes de reemplazar el código y se detiene si falla. La desinstalación quita la entrada de cron y conserva las copias.</li><li>El registro <code>/var/log/sori.log</code> rota cada semana. Se conservan siete rotaciones. La más reciente queda sin comprimir.</li><li>La clave <code>BACKUP_DIR=/etc/bak/sori</code> en <code>sori.env</code> es obligatoria. Sin ella el respaldo no se ejecuta. El instalador la escribe; la actualización nunca toca <code>sori.env</code>, así que en una instalación existente agrega la clave tú.</li><li>La opción <code>--restore</code> lista las copias con su fecha y pide elegir una; Enter cancela. Muestra lo que reemplaza y pide escribir <code>RESTORE</code>. Antes de cambiar nada toma una copia nueva y se detiene si falla. Detiene Apache, restaura <code>/etc/sori</code>, el sitio (y lo activa), el cron y el código instalado, carga los volcados de la base de control y de todos los clientes, pone al usuario de la base la clave del <code>sori.env</code> restaurado, y arranca Apache. Se pierde lo hecho después de la fecha de la copia. Si <code>soribk.sh</code> y <code>sori_env.sh</code> están instalados, se conservan esas versiones. Si falta alguno, ambos se recuperan del respaldo. Los archivos que hoy existen y no estaban en la copia se conservan. Si falla a medias, Apache queda detenido y el mensaje lo indica: ejecuta <code>--restore</code> otra vez. Al terminar bien, enciende Apache, salvo que ya estuviera apagado antes de restaurar. Solo acepta las rutas que guarda el respaldo. El archivo <code>sori.env</code> de la copia debe incluir <code>BACKUP_DIR=/etc/bak/sori</code>. Antes de pedir confirmación, rechaza la copia si falta <code>DB_PASS</code> o está vacía.</li><li><code>--restore</code> funciona aunque <code>sori.env</code> falte o esté dañado.</li><li>Si la restauración falla, la copia elegida se conserva. Puede haber más de tres copias hasta la siguiente que termine bien.</li></ul>

Ejemplo de `--restore`:

```text
2026-12-11 20:35:59 INFO: soribk start...

==== SORI Restore ====
1) 2026-12-11 20:33:04
2) 2026-12-11 20:25:01
3) 2026-12-11 20:23:59
Select backup [Enter cancels]: 1

This replaces /etc/sori, /var/www/sori, the Apache site, the cron
entry and 3 database(s) with the backup of 2026-12-11 20:33:04.
Everything done after that date is lost.
A new backup is made first.
Type RESTORE to continue: RESTORE
2026-12-11 20:36:13 INFO: 3 databases dumped
Compressing...
2026-12-11 20:36:17 INFO: backup written to soribk_20261211_203559.zip
2026-12-11 20:36:51 INFO: restored the backup of 2026-12-11 20:33:04
2026-12-11 20:36:51 INFO: soribk done
```

### Instalación

<ul><li>No pregunta nada. Instala los paquetes que falten: <code>apache2</code>, <code>apache2-bin</code>, <code>apache2-data</code>, <code>apache2-doc</code>, <code>apache2-utils</code>, <code>libapache2-mod-php</code>, <code>php-cli</code>, <code>php-mysql</code>, <code>php-mbstring</code>, <code>mariadb-server</code>, <code>mariadb-client</code>, <code>mdbtools</code>, <code>curl</code>, <code>zip</code>, <code>unzip</code>, <code>cron</code>, <code>coreutils</code>, <code>findutils</code>, <code>util-linux</code>, <code>diffutils</code>, <code>grep</code>, <code>sed</code>, <code>openssl</code>, <code>iproute2</code> y <code>logrotate</code>. Si instala <code>apache2</code>, reinstala <code>apache2-doc</code> después.</li><li>Crea <code>/var/www/sori</code> para el código, <code>/etc/sori</code> para la configuración y <code>/var/lib/sori</code> para las sesiones abiertas.</li><li>Agrega el sitio de Apache <code>sori.conf</code> en el puerto <code>10600</code>, para el propio servidor y la red local. Se conservan los ajustes existentes de Apache y MariaDB, y se recarga Apache.</li><li>Crea la base <code>sori</code> y el usuario de base de datos <code>sori</code>, que puede leer y escribir datos pero no cambiar la estructura.</li><li>Crea el usuario de plataforma <code>admin</code>. Al reinstalar sobre bases conservadas, mantiene ese usuario y su contraseña. También añade a las bases de los clientes las tablas nuevas de SORI.</li><li>Se detiene si existe el usuario de base de datos <code>sori</code> sin la base <code>sori</code>.</li><li>Se detiene si el puerto está ocupado, si SORI ya está instalado o si hay otro servidor web instalado (<code>nginx</code>, <code>lighttpd</code> o <code>caddy</code>).</li></ul>

### Actualización y desinstalación

<ul><li>La actualización instala los paquetes que falten, reemplaza el código en <code>/var/www/sori</code> y recarga Apache. Conserva <code>sori.env</code> y todas las bases.</li><li>La desinstalación elimina <code>/var/www/sori</code>, <code>/etc/sori</code>, <code>/var/lib/sori</code> y el sitio de Apache, tras tu confirmación. La respuesta por defecto es no.</li><li>Las bases solo se borran si confirmas por segunda vez. La respuesta por defecto es no.</li><li>Los paquetes nunca se eliminan.</li></ul>

## ⚠️ ADVERTENCIA: ACCESO A LA RED

---

Este proyecto está diseñado para usarse en una red local (LAN). No cuenta con las medidas de seguridad necesarias para exponerlo directamente a Internet. Si se requiere acceso desde Internet, se recomienda utilizar un túnel bajo demanda en lugar de abrir puertos directamente. Así, el acceso se habilita cuando hace falta y el servidor no queda expuesto permanentemente.

**Túnel opcional:**
- [Cloudflare Tunnel con Zero Trust (recomendado)](https://raw.githubusercontent.com/maravento/vault/master/scripts/bash/cftunnel.sh)

## AVISO

---

<strong>Este repositorio</strong>
      <ul>
        <li>Puede incluir componentes de terceros.</li>
        <li>No acepta Pull Requests. Los cambios deben proponerse mediante Issues.</li>
        <li>Este proyecto no soporta retrocompatibilidad. Las nuevas versiones pueden requerir cambios de configuración o una reinstalación.</li>
      </ul>

## DESCARGO DE RESPONSABILIDAD

---

EL SOFTWARE SE PROPORCIONA «TAL CUAL», SIN GARANTÍA DE NINGÚN TIPO, EXPRESA O IMPLÍCITA, INCLUIDAS, ENTRE OTRAS, LAS GARANTÍAS DE COMERCIABILIDAD, IDONEIDAD PARA UN FIN PARTICULAR Y NO INFRACCIÓN. EN NINGÚN CASO LOS AUTORES O TITULARES DE LOS DERECHOS SERÁN RESPONSABLES DE RECLAMACIÓN, DAÑO U OTRA RESPONSABILIDAD, YA SEA EN UNA ACCIÓN CONTRACTUAL, EXTRACONTRACTUAL O DE OTRO TIPO, QUE SURJA DEL SOFTWARE, DE SU USO O DE OTRAS OPERACIONES CON EL SOFTWARE.
